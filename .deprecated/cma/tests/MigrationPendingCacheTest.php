<?php
/**
 * MigrationPendingCacheTest — getPendingMigrationsCached(): de lijst openstaande migraties blijft in APCu staan, zodat de schema-lookups van
 * getPendingMigrations() (per afgeronde addColumn-migratie een tabel- en kolomlookup) niet bij elke adminpagina draaien.
 *   - tweede aanroep: uit APCu, getPendingMigrations() draait niet opnieuw;
 *   - $force: rekent opnieuw en ververst de uitkomst (het migratiescherm);
 *   - invalidatePendingCache() (na een uitvoer) maakt de opgeslagen uitkomst ongeldig;
 *   - zonder APCu: gewoon getPendingMigrations().
 * Vereist APCu met apc.enable_cli=1 voor de cachetests (anders overgeslagen).
 *
 * Run with: php -d apc.enable_cli=1 cma/tests/TestRunner.php MigrationPendingCacheTest
 */
require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../classes/Services/MigrationService.php';

use Cma\Services\MigrationService;

class MigrationPendingCacheTest extends TestCase
{
    private function dienst(array &$teller, array $uitkomst)
    {
        return new class($teller, $uitkomst) extends MigrationService {
            public function __construct(private array &$teller, private array $uitkomst)
            {
                parent::__construct();
            }
            public function getPendingMigrations(): array
            {
                $this->teller['n']++;
                return $this->uitkomst;
            }
        };
    }

    private function apcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    public function testDeTweedeAanroepKomtUitApcu(): void
    {
        if (!$this->apcu()) {
            return;
        }
        MigrationService::invalidatePendingCache();
        $t = ['n' => 0];
        $d = $this->dienst($t, [['version' => '9.9.9', '_source' => 'platform']]);
        $this->assertSame('9.9.9', $d->getPendingMigrationsCached()[0]['version']);
        $d->getPendingMigrationsCached();
        $d->getPendingMigrationsCached();
        $this->assertSame(1, $t['n'], 'de dure controle draaide één keer voor drie pagina\'s');
    }

    public function testForceRekentOpnieuwEnVerverstDeUitkomst(): void
    {
        if (!$this->apcu()) {
            return;
        }
        MigrationService::invalidatePendingCache();
        $t = ['n' => 0];
        $d = $this->dienst($t, [['version' => '1.0.0', '_source' => 'platform']]);
        $d->getPendingMigrationsCached();
        $d->getPendingMigrationsCached(true);
        $this->assertSame(2, $t['n'], 'het migratiescherm rekent altijd opnieuw');
        $d->getPendingMigrationsCached();
        $this->assertSame(2, $t['n'], 'en de verse uitkomst is weer opgeslagen');
    }

    public function testEenUitvoerMaaktDeOpgeslagenUitkomstOngeldig(): void
    {
        if (!$this->apcu()) {
            return;
        }
        MigrationService::invalidatePendingCache();
        $t = ['n' => 0];
        $d = $this->dienst($t, [['version' => '1.0.0', '_source' => 'platform']]);
        $d->getPendingMigrationsCached();
        MigrationService::invalidatePendingCache();
        $d->getPendingMigrationsCached();
        $this->assertSame(2, $t['n'], 'na een uitvoer wordt opnieuw gekeken');
        MigrationService::clearCache();
        $d->getPendingMigrationsCached();
        $this->assertSame(3, $t['n'], 'clearCache() doet hetzelfde');
    }

    public function testEenLegeLijstWordtOokOnthouden(): void
    {
        if (!$this->apcu()) {
            return;
        }
        MigrationService::invalidatePendingCache();
        $t = ['n' => 0];
        $d = $this->dienst($t, []);
        $this->assertSame([], $d->getPendingMigrationsCached());
        $d->getPendingMigrationsCached();
        $this->assertSame(1, $t['n'], 'ook "niets openstaand" is een uitkomst: geen lookups per pagina');
    }

    public function testDeBootstrapEnHetMigratieschermGebruikenDeCache(): void
    {
        $b = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertStringContainsString('getPendingMigrationsCached()', $b);
        $this->assertStringNotContainsString('->getPendingMigrations()', $b, 'de bootstrap rekent niet zelf');
        $t = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_migrations.php');
        $this->assertStringContainsString('getPendingMigrationsCached(true)', $t, 'het scherm dwingt een verse controle af');
    }

    public function testEenUitvoerInvalideertDeCache(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/Services/MigrationService.php');
        $this->assertTrue(substr_count($src, 'self::invalidatePendingCache();') >= 2, 'clearCache() en de registratie van een versie');
    }
}
