<?php
/**
 * MigrationDoorverwijzingTest.php — een beheerder met een nodige openstaande migratie gaat eerst naar Platform updates, in de schil
 * met de bovenbalk en een leeg menu (MigrationService::doorverwijzingNaarMigraties, isNodig). Zonder die stap faalt het dashboard op
 * een niet-bijgewerkte database ("Kan activiteit niet laden") en verschijnt de melding nergens, want het dashboard heeft geen werkbalk.
 * Een migratie die alleen gegevens of instellingen bijwerkt, kan wachten en stuurt niet door.
 *
 *   php tests/TestRunner.php MigrationDoorverwijzingTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/MigrationService.php';

use Cma\Services\MigrationService;

class MigrationDoorverwijzingTest extends TestCase
{
    private const SCHIL = 'main.php?page=tools.php&tool=migrations&bijwerken=1';

    /** @var list<string> tijdelijke scriptbestanden, weg in tearDown */
    private array $bestanden = [];

    private function naar(string $uri, string $methode = 'GET', bool $popup = false, string $bestemming = ''): ?string
    {
        return MigrationService::doorverwijzingNaarMigraties($methode, $uri, $popup, $bestemming);
    }

    /** Een migratie met één runPhp-script met deze inhoud, naast een eigen manifest (_sourceDir), zoals een sitemigratie. */
    private function scriptMigratie(string $inhoud, string $soort = 'runPhp'): array
    {
        $map = sys_get_temp_dir() . '/migratie_nodig_' . getmypid();
        @mkdir($map, 0777, true);
        $naam = 'x_' . count($this->bestanden) . ($soort === 'runPhp' ? '.php' : '.sql');
        file_put_contents($map . '/' . $naam, $inhoud);
        $this->bestanden[] = $map . '/' . $naam;
        return ['version' => '0.1.0', 'description' => 'proef', '_sourceDir' => $map, 'changes' => [['type' => $soort, 'script' => $naam]]];
    }

    public function tearDown(): void
    {
        foreach ($this->bestanden as $f) {
            @unlink($f);
        }
        if ($this->bestanden !== []) {
            @rmdir(dirname($this->bestanden[0]));
        }
        $this->bestanden = [];
    }

    public function testGewoonSchermGaatNaarDeSchilMetLeegMenu(): void
    {
        $this->assertSame('/cma/' . self::SCHIL, $this->naar('/cma/dashboard'), 'dashboard');
        $this->assertSame('/cma/' . self::SCHIL, $this->naar('/cma/form.php?form=x'), 'formulier, met querystring');
        $this->assertSame('/CMA/' . self::SCHIL, $this->naar('/CMA/main.php'), 'hoofdletters in de map blijven');
        $this->assertSame('/sub/cma/' . self::SCHIL, $this->naar('/sub/cma/dashboard'), 'site in een submap');
        $this->assertSame('/cma/' . self::SCHIL, $this->naar('/cma/dashboard', 'GET', false, 'document'), 'Sec-Fetch-Dest: document');
    }

    public function testInEenIframeAlleenDePaginaZelf(): void
    {
        // Geen schil in de schil: in een iframe van de CMA komt alleen Platform updates.
        $this->assertSame('/cma/tools/tools_migrations.php?bijwerken=1', $this->naar('/cma/form.php?form=x', 'GET', false, 'iframe'));
        $this->assertSame('/cma/tools/tools_migrations.php?bijwerken=1', $this->naar('/cma/form.php?form=x', 'GET', false, 'Frame'));
    }

    public function testWatDeSchilZelfOphaaltNiet(): void
    {
        $this->assertNull($this->naar('/cma/main.php?nomenu&page=form.php', 'GET'), 'nomenu: de inhoud die de schil ophaalt');
        $this->assertNull($this->naar('/cma/main.php?nomenu=1&page=dashboard.php', 'GET'), 'nomenu met waarde');
        $this->assertNull($this->naar('/cma/dashboard', 'GET', false, 'empty'), 'fetch of XHR');
        $this->assertNull($this->naar('/cma/dashboard', 'GET', false, 'script'), 'script');
        $this->assertNull($this->naar('/cma/dashboard', 'GET', false, 'image'), 'afbeelding');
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

    public function testStructuurwijzigingIsNodigEenIndexNiet(): void
    {
        $m = static fn(array $wijziging): array => ['version' => '1.0.0', 'changes' => [$wijziging]];
        $this->assertTrue(MigrationService::isNodig($m(['type' => 'addColumn', 'database' => 'data', 'table' => 't', 'column' => 'k'])), 'addColumn');
        $this->assertTrue(MigrationService::isNodig($m(['type' => 'renameTable', 'database' => 'data', 'oldName' => 'a', 'newName' => 'b'])), 'renameTable');
        $this->assertTrue(MigrationService::isNodig($m(['type' => 'dropColumn', 'database' => 'data', 'table' => 't', 'column' => 'k'])), 'dropColumn');
        $this->assertFalse(MigrationService::isNodig($m(['type' => 'addIndex', 'database' => 'data', 'table' => 't', 'columns' => ['k'], 'indexName' => 'i'])), 'addIndex');
        $this->assertFalse(MigrationService::isNodig($m(['type' => 'addColumn', 'optional' => true, 'database' => 'data', 'table' => 't', 'column' => 'k'])), 'optioneel telt niet');
        $this->assertFalse(MigrationService::isNodig(['version' => '1.0.0', 'changes' => []]), 'geen wijzigingen');
        $this->assertFalse(MigrationService::isNodig(['version' => '1.0.0']), 'zonder changes');
    }

    public function testSqlAlleenNodigAlsHijDeOpbouwVerandert(): void
    {
        $sql = static fn(string $q): array => ['version' => '1.0.0', 'changes' => [['type' => 'runSql', 'database' => 'data', 'sql' => $q]]];
        $this->assertTrue(MigrationService::isNodig($sql('ALTER TABLE tblX ADD COLUMN Y TEXT(50)')), 'ALTER TABLE');
        $this->assertTrue(MigrationService::isNodig($sql("create table tblX (ID AUTOINCREMENT)")), 'kleine letters');
        $this->assertFalse(MigrationService::isNodig($sql("UPDATE tblX SET Y = 'a' WHERE Z IS NULL")), 'gegevens bijwerken');
        $this->assertFalse(MigrationService::isNodig($sql("-- ALTER TABLE tblX zit al in 1.2.0\nUPDATE tblX SET Y = 1")), 'alleen in commentaar');
    }

    public function testScriptNodigAlsHetDeOpbouwVerandert(): void
    {
        $this->assertTrue(MigrationService::isNodig($this->scriptMigratie("<?php\nDatabase::executeDdl(\$c, 'CREATE TABLE tblAandacht (ID AUTOINCREMENT)');\n")), 'CREATE TABLE');
        $this->assertTrue(MigrationService::isNodig($this->scriptMigratie("<?php\n\$c->exec(\"ALTER TABLE \$tabel ADD COLUMN \$kolom LONG\");\n")), 'ALTER TABLE met variabelen');
        $this->assertTrue(MigrationService::isNodig($this->scriptMigratie("<?php\nDatabase::addColumnPDO(\$c, 'tblUsers', 'prefX', 'INTEGER', '0');\n")), 'addColumnPDO');
        $this->assertTrue(MigrationService::isNodig($this->scriptMigratie("ALTER TABLE tblX ADD COLUMN Y LONG;", 'runSqlScript')), 'SQL-script');
    }

    public function testScriptMetAlleenGegevensOfInstellingenKanWachten(): void
    {
        $this->assertFalse(MigrationService::isNodig($this->scriptMigratie("<?php\n// Geen ALTER TABLE meer nodig: de kolom bestaat sinds 0.40.0.\n\$env = EnvFile::withKey(\$env, 'X', 'live');\n")), '.env en commentaar');
        $this->assertFalse(MigrationService::isNodig($this->scriptMigratie("<?php\n/** Maakt geen CREATE TABLE. */\nDatabase::execute(\"UPDATE tblTeksten SET Tekst = ?\", ['a']);\n")), 'tekst bijwerken');
        $this->assertFalse(MigrationService::isNodig($this->scriptMigratie("-- DROP TABLE tblOud is al weg\nUPDATE tblX SET Y = 1;", 'runSqlScript')), 'SQL-script met commentaar');
    }

    public function testOntbrekendScriptTeltAlsNodig(): void
    {
        $m = $this->scriptMigratie("<?php\n");
        $m['changes'][0]['script'] = 'bestaat_niet.php';
        $this->assertTrue(MigrationService::isNodig($m), 'niet te zeggen dat hij kan wachten');
    }

    public function testRegisterEnDriftGaanVoor(): void
    {
        $index = ['type' => 'addIndex', 'database' => 'data', 'table' => 't', 'columns' => ['k'], 'indexName' => 'i'];
        $kolom = ['type' => 'addColumn', 'database' => 'data', 'table' => 't', 'column' => 'k'];
        $this->assertTrue(MigrationService::isNodig(['version' => '1.0.0', 'nodig' => true, 'changes' => [$index]]), 'nodig: true');
        $this->assertFalse(MigrationService::isNodig(['version' => '1.0.0', 'nodig' => false, 'changes' => [$kolom]]), 'nodig: false');
        $this->assertTrue(MigrationService::isNodig(['version' => '1.0.0', '_drift' => 'kolom ontbreekt: t.k', 'changes' => [$index]]), 'kolom weer weg');
    }

    public function testNodigeMigratiesHoudtDeVolgorde(): void
    {
        $kolom = ['type' => 'addColumn', 'database' => 'data', 'table' => 't', 'column' => 'k'];
        $index = ['type' => 'addIndex', 'database' => 'data', 'table' => 't', 'columns' => ['k'], 'indexName' => 'i'];
        $lijst = [
            ['_id' => 'platform:2.0.0', 'version' => '2.0.0', 'changes' => [$index]],
            ['_id' => 'platform:2.1.0', 'version' => '2.1.0', 'changes' => [$kolom]],
            ['_id' => 'site:0.5.0', 'version' => '0.5.0', 'nodig' => true, 'changes' => []],
        ];
        $this->assertSame(['platform:2.1.0', 'site:0.5.0'], array_column(MigrationService::nodigeMigraties($lijst), '_id'));
        $this->assertSame([], MigrationService::nodigeMigraties([]), 'lege lijst');
    }
}
