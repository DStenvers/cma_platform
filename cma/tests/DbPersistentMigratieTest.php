<?php
/**
 * Migratie 9.30.0: DB_PERSISTENT uit de .env-bestanden van de site (EnvFile::withoutKey). Alleen die regel gaat weg; de schrijfpauze, andere
 * regels, commentaar en regeleinden blijven byte voor byte staan. Een tweede run verandert niets.
 *
 *   php cma/tests/TestRunner.php DbPersistentMigratieTest
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\DatabaseRelease;
use App\Library\EnvFile;

class DbPersistentMigratieTest extends TestCase
{
    private string $root = '';

    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_dbpersistent_' . getmypid() . '_' . mt_rand();
        @mkdir($this->root, 0775, true);
        DatabaseRelease::useRoot($this->root);
    }

    public function tearDown(): void
    {
        foreach (glob($this->root . '/.env*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->root);
        DatabaseRelease::useRoot(null);
    }

    public function testWithoutKeyHaaltAlleenDieRegelWeg(): void
    {
        $in = "# database\r\nDB_PERSISTENT=on\r\nDB_PERSISTENT_WRITE_PAUSE=20\r\n  export DB_PERSISTENT = off\r\nAPP=x\r\nMY_DB_PERSISTENT=1\r\n# DB_PERSISTENT=off\r\nDB_PERSISTENT=auto";
        $uit = EnvFile::withoutKey($in, 'DB_PERSISTENT');
        $this->assertSame("# database\r\nDB_PERSISTENT_WRITE_PAUSE=20\r\nAPP=x\r\nMY_DB_PERSISTENT=1\r\n# DB_PERSISTENT=off\r\n", $uit);
        $this->assertSame("A=1\nB=2\n", EnvFile::withoutKey("A=1\nDB_PERSISTENT=off\nB=2\n", 'DB_PERSISTENT'), 'LF blijft LF');
        $this->assertSame($uit, EnvFile::withoutKey($uit, 'DB_PERSISTENT'), 'idempotent');
    }

    public function testMigratieMaaktDeEnvBestandenSchoon(): void
    {
        file_put_contents($this->root . '/.env', "APP_ENVIRONMENT=T\r\nDB_PERSISTENT=off\r\nDB_PERSISTENT_WRITE_PAUSE=15\r\n");
        file_put_contents($this->root . '/.env.production', "DB_PERSISTENT=on\n");
        file_put_contents($this->root . '/.env.test', "APP=x\n");
        $r = include dirname(__DIR__) . '/migrations/9.30.0_db_persistent_weg.php';
        $this->assertTrue($r['success']);
        $this->assertStringContainsString('.env, .env.production', $r['message']);
        $this->assertSame("APP_ENVIRONMENT=T\r\nDB_PERSISTENT_WRITE_PAUSE=15\r\n", file_get_contents($this->root . '/.env'));
        $this->assertSame('', file_get_contents($this->root . '/.env.production'));
        $this->assertSame("APP=x\n", file_get_contents($this->root . '/.env.test'), 'zonder de regel: ongemoeid');
        $r = include dirname(__DIR__) . '/migrations/9.30.0_db_persistent_weg.php';
        $this->assertSame('DB_PERSISTENT stond in geen enkel .env-bestand', $r['message'], 'tweede run: niets te doen');
    }

    public function testMigratieStaatInHetManifest(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/migrations.json'), true);
        $scripts = [];
        foreach ($manifest['migrations'] ?? [] as $m) {
            foreach ($m['changes'] ?? [] as $c) {
                $scripts[$m['version']] = $c['script'] ?? null;
            }
        }
        $this->assertSame('migrations/9.30.0_db_persistent_weg.php', $scripts['9.30.0'] ?? null);
    }
}
