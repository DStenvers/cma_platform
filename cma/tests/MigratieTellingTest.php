<?php
/**
 * MigratieTellingTest — welke migraties openstaan wordt geteld bij het inloggen, na een uitvoer en door de deploy; een CMA-pagina leest
 * alleen het vlagbestand (MigrationFlag) en telt zelf alleen opnieuw als een migratieregister nieuwer is dan de laatste telling
 * (MigrationService::registersNieuwerDanTelling()), bijvoorbeeld na een composer update.
 *
 *   php tests/TestRunner.php MigratieTellingTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/MigrationService.php';

use App\Library\MigrationFlag;
use Cma\Services\MigrationService;

class MigratieTellingTest extends TestCase
{
    private string $dir = '';
    private string $extra = '';
    /** @var mixed */
    private $bewaardeBronnen;

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/migratietelling_' . getmypid() . '_' . mt_rand();
        mkdir($this->dir, 0777, true);
        $this->bewaardeBronnen = \App\Library\Application::get('migration_sources_extra', null);
        \App\Library\Application::set('migration_sources_extra', []);
    }

    public function tearDown(): void
    {
        \App\Library\Application::set('migration_sources_extra', $this->bewaardeBronnen ?? []);
        MigrationFlag::sync(0, $this->dir);
        @unlink(MigrationFlag::tellingPath($this->dir));
        @rmdir($this->dir . DIRECTORY_SEPARATOR . '.cache');
        if ($this->extra !== '') {
            @unlink($this->extra);
        }
        @rmdir($this->dir);
    }

    private function zetTelling(int $tijd): void
    {
        MigrationFlag::sync(0, $this->dir);
        touch(MigrationFlag::tellingPath($this->dir), $tijd);
    }

    private function platformRegister(): string
    {
        return __DIR__ . '/../config/migrations.json';
    }

    public function testNooitGeteldTeltAlsGewijzigd(): void
    {
        $this->assertTrue(MigrationService::registersNieuwerDanTelling($this->dir));
    }

    public function testNaEenTellingNietOpnieuw(): void
    {
        $this->zetTelling((int) filemtime($this->platformRegister()) + 60);
        $this->assertFalse(MigrationService::registersNieuwerDanTelling($this->dir), 'het register is ouder dan de telling: alleen de vlag lezen');
    }

    public function testEenNieuwerPlatformregisterTeltOpnieuw(): void
    {
        $this->zetTelling((int) filemtime($this->platformRegister()) - 60);
        $this->assertTrue(MigrationService::registersNieuwerDanTelling($this->dir), 'een composer update zette een nieuwer register neer');
    }

    public function testEenNieuwerRegisterVanDeSiteTeltOpnieuw(): void
    {
        $this->zetTelling((int) filemtime($this->platformRegister()) + 60);
        $this->extra = $this->dir . DIRECTORY_SEPARATOR . 'site_migrations.json';
        file_put_contents($this->extra, '{"migrations":[]}');
        touch($this->extra, (int) filemtime($this->platformRegister()) + 120);
        \App\Library\Application::set('migration_sources_extra', [['name' => 'site', 'file' => $this->extra]]);
        $this->assertTrue(MigrationService::registersNieuwerDanTelling($this->dir), 'een nieuwe sitemigratie');
    }

    public function testEenBronZonderNaamOfBestandTeltNietMee(): void
    {
        $this->zetTelling((int) filemtime($this->platformRegister()) + 60);
        \App\Library\Application::set('migration_sources_extra', [['name' => '', 'file' => __FILE__], ['name' => 'x'], 'onzin']);
        $this->assertFalse(MigrationService::registersNieuwerDanTelling($this->dir));
    }

    public function testDeBootstrapLeestAlleenHetVlagbestand(): void
    {
        $bron = (string) file_get_contents(__DIR__ . '/../bootstrap.inc');
        $begin = strpos($bron, 'SECTION: Migration Check');
        $eind = strpos($bron, "phase('migrations')", (int) $begin);
        $this->assertTrue($begin !== false && $eind !== false, 'de migratiesectie staat in de bootstrap');
        $sectie = substr($bron, (int) $begin, (int) $eind - (int) $begin);
        $this->assertStringContainsString('MigrationFlag::count()', $sectie, 'het aantal uit het vlagbestand');
        $this->assertStringContainsString('registersNieuwerDanTelling()', $sectie, 'alleen opnieuw tellen na een nieuwer register');
        $this->assertFalse(str_contains($sectie, 'getPendingMigrations('), 'geen volledige controle op elke pagina');
    }

    public function testInloggenTeltEnZetDeVlag(): void
    {
        $bron = (string) file_get_contents(__DIR__ . '/../classes/SecurityHelper.php');
        $start = strpos($bron, 'public static function startSession(');
        $this->assertTrue($start !== false);
        $functie = substr($bron, (int) $start, (int) strpos($bron, "\n    }", (int) $start) - (int) $start);
        $this->assertStringContainsString('->syncFlag()', $functie, 'elk inlogpad (wachtwoord, e-mailcode, SSO, inloggen als) telt één keer');
    }
}
