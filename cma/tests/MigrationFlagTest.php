<?php
/**
 * MigrationFlagTest.php — het vlagbestand migrations_pending.flag (App\Library\MigrationFlag): zetten bij openstaande migraties, wissen als er geen zijn, tellen, en de banner
 * die alleen met de vlag verschijnt en alleen "vereist" zegt als een migratie nodig is. Werkt in een tijdelijke map (de root wordt meegegeven), dus zonder site of database.
 *
 *   php tests/TestRunner.php MigrationFlagTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../../src/helpers/MigrationFlag.php';

use App\Library\MigrationFlag;

class MigrationFlagTest extends TestCase
{
    private string $dir = '';

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/migrationflag_' . getmypid() . '_' . mt_rand();
        mkdir($this->dir, 0777, true);
    }

    public function tearDown(): void
    {
        MigrationFlag::sync(0, $this->dir);
        @unlink(MigrationFlag::tellingPath($this->dir));
        @rmdir($this->dir . DIRECTORY_SEPARATOR . '.cache');
        @rmdir($this->dir);
    }

    public function testElkeTellingNoteertHetMomentOokZonderOpenstaande(): void
    {
        $this->assertNull(MigrationFlag::geteldOp($this->dir), 'nooit geteld');
        MigrationFlag::sync(0, $this->dir);
        $this->assertFalse(MigrationFlag::exists($this->dir), 'niets open: geen vlag');
        $t = MigrationFlag::geteldOp($this->dir);
        $this->assertNotNull($t, 'maar het moment van tellen staat er wel');
        $this->assertTrue(abs($t - time()) <= 2, 'het moment is nu');
        MigrationFlag::sync(2, $this->dir);
        $this->assertNotNull(MigrationFlag::geteldOp($this->dir), 'ook met openstaande migraties');
    }

    public function testOpenstaandZetDeVlagMetHetAantal(): void
    {
        MigrationFlag::sync(3, $this->dir);
        $this->assertTrue(MigrationFlag::exists($this->dir), 'de vlag staat er');
        $this->assertEquals(3, MigrationFlag::count($this->dir), 'het aantal staat in de vlag');
    }

    public function testNietsOpenstaandWistDeVlag(): void
    {
        MigrationFlag::sync(2, $this->dir);
        MigrationFlag::sync(0, $this->dir);
        $this->assertFalse(MigrationFlag::exists($this->dir), 'de vlag is weg');
        $this->assertEquals(0, MigrationFlag::count($this->dir), 'zonder vlag is het aantal 0');
    }

    public function testWissenZonderVlagIsGoed(): void
    {
        MigrationFlag::sync(0, $this->dir);
        $this->assertFalse(MigrationFlag::exists($this->dir), 'geen vlag en geen fout');
    }

    public function testBijwerkenOverschrijftHetAantal(): void
    {
        MigrationFlag::sync(5, $this->dir);
        MigrationFlag::sync(1, $this->dir);
        $this->assertEquals(1, MigrationFlag::count($this->dir), 'het laatste aantal telt');
    }

    public function testBestandHeetMigrationsPendingFlagInDeRoot(): void
    {
        $this->assertEquals($this->dir . DIRECTORY_SEPARATOR . 'migrations_pending.flag', MigrationFlag::path($this->dir), 'het pad');
    }

    public function testBannerAlleenMetVlag(): void
    {
        $this->assertSame('', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir), 'zonder vlag geen banner');
        MigrationFlag::sync(2, $this->dir, 1);
        $this->assertStringContainsString('Er zijn migraties vereist.', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir));
        $this->assertStringContainsString('href="/cma/tools.php?tool=migrations"', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '/', $this->dir), 'de link');
    }

    public function testBannerZegtVereistAlleenAlsEenMigratieNodigIs(): void
    {
        MigrationFlag::sync(2, $this->dir, 0);
        $this->assertSame(0, MigrationFlag::nodig($this->dir), 'twee open, geen nodig');
        $html = MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir);
        $this->assertStringContainsString('Er staan migraties klaar.', $html, 'alleen migraties die kunnen wachten');
        $this->assertFalse(str_contains($html, 'vereist'), 'niet "vereist" als er geen nodig is');

        MigrationFlag::sync(2, $this->dir, 2);
        $this->assertSame(2, MigrationFlag::nodig($this->dir));
        $this->assertStringContainsString('Er zijn migraties vereist.', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir));

        // Een vlag zonder het aantal nodige (onbekend): vereist, zoals altijd
        MigrationFlag::sync(1, $this->dir);
        $this->assertNull(MigrationFlag::nodig($this->dir), 'onbekend');
        $this->assertStringContainsString('Er zijn migraties vereist.', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir));

        MigrationFlag::sync(0, $this->dir, 0);
        $this->assertSame(0, MigrationFlag::nodig($this->dir), 'zonder vlag: 0');
        $this->assertSame('', MigrationFlag::bannerHtml('cma/tools.php?tool=migrations', '', $this->dir), 'geen open migraties, geen banner');
    }
}
