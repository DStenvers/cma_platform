<?php

declare(strict_types=1);

/**
 * De toegepaste migratieversie bij het opstarten: een nieuwe site heeft nog geen _cma_version, en dat mag migrate.php niet tegenhouden.
 *
 * Run with: php cma/tests/TestRunner.php BootstrapNieuweSiteTest
 */

require_once __DIR__ . '/TestRunner.php';

class BootstrapNieuweSiteTest extends TestCase
{
    private function versie(\PDO $pdo): string
    {
        return (new \ReflectionMethod(\App\Library\Bootstrap::class, 'appliedMigrationVersion'))->invoke(null, $pdo);
    }

    private function pdo(): \PDO
    {
        return new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    }

    public function testZonderVersietabelIsHetEenNieuweSite(): void
    {
        $this->assertSame('0.0.0', $this->versie($this->pdo()));
    }

    public function testDeHoogsteVersieTeltEnNietDeLaatsteRij(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE _cma_version (version TEXT)');
        $this->assertSame('0.0.0', $this->versie($pdo), 'lege tabel');
        $pdo->exec("INSERT INTO _cma_version VALUES ('9.31.0'), ('9.4.0')");
        $this->assertSame('9.31.0', $this->versie($pdo));
    }

    public function testEenOnleesbareTabelIsGeenNieuweSite(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE _cma_version (iets_anders TEXT)');
        $fout = null;
        try {
            $this->versie($pdo);
        } catch (\Throwable $e) {
            $fout = $e;
        }
        $this->assertNotNull($fout, 'de fout komt door en wordt geen 0.0.0');
    }
}
