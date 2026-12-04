<?php
/**
 * SqlLeesApiTest — de voorwaarden van de alleen-lezen SQL-ingang (api/sql-lezen.php) en de login-uitzonderingen van de CMA.
 *
 * Run with: php cma/tests/TestRunner.php SqlLeesApiTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/classes/Services/SqlLeesApi.php';
require_once dirname(__DIR__) . '/classes/LoginUitzondering.php';

use Cma\LoginUitzondering;
use Cma\Services\SqlLeesApi;

class SqlLeesApiTest extends TestCase
{
    private function config(): array
    {
        return ['sleutelHash' => hash('sha256', 'proef'), 'geldigTot' => '2027-03-31', 'databases' => ['data', 'rt', 'users']];
    }

    public function testAlleenMetSleutelBuitenProductieEnBinnenDeTermijn(): void
    {
        $c = $this->config();
        $this->assertTrue(SqlLeesApi::magBinnen($c, 'T', 'proef', '2027-01-01', true));
        $this->assertFalse(SqlLeesApi::magBinnen($c, 'P', 'proef', '2027-01-01', true), 'productie');
        $this->assertFalse(SqlLeesApi::magBinnen($c, '', 'proef', '2027-01-01', true), 'onbekende omgeving');
        $this->assertFalse(SqlLeesApi::magBinnen($c, 'T', 'proef', '2027-01-01', false), 'test zonder https');
        $this->assertFalse(SqlLeesApi::magBinnen($c, 'T', 'fout', '2027-01-01', true));
        $this->assertFalse(SqlLeesApi::magBinnen($c, 'T', '', '2027-01-01', true));
        $this->assertFalse(SqlLeesApi::magBinnen($c, 'T', 'proef', '2027-04-01', true), 'verlopen');
        $this->assertFalse(SqlLeesApi::magBinnen(null, 'L', 'proef', '2027-01-01', false), 'niet ingesteld');
    }

    public function testOverHetInternetAlleenViaHttps(): void
    {
        $this->assertTrue(SqlLeesApi::veiligeVerbinding(['HTTPS' => 'on', 'REMOTE_ADDR' => '8.8.8.8']));
        $this->assertTrue(SqlLeesApi::veiligeVerbinding(['REMOTE_ADDR' => '172.30.208.5']));
        $this->assertFalse(SqlLeesApi::veiligeVerbinding(['HTTPS' => 'off', 'REMOTE_ADDR' => '8.8.8.8']));
        $this->assertFalse(SqlLeesApi::veiligeVerbinding([]));
    }

    public function testEenZwareVraagWordtOpPostgresAfgekapt(): void
    {
        $this->assertSame(['SET TRANSACTION READ ONLY', 'SET LOCAL statement_timeout = ' . SqlLeesApi::TIJDSLIMIET_MS], SqlLeesApi::postgresVooraf());
        $this->assertSame('SELECT * FROM (WITH a AS (SELECT 1) SELECT * FROM a) AS sql_lezen LIMIT 201', SqlLeesApi::postgresBegrensd('WITH a AS (SELECT 1) SELECT * FROM a'));
        $bron = (string) file_get_contents(dirname(__DIR__) . '/api/sql-lezen.php');
        $this->assertTrue(strpos($bron, 'postgresVooraf()') !== false && strpos($bron, 'postgresBegrensd($sql)') !== false);
    }

    public function testNooitDeGebruikersdatabase(): void
    {
        $this->assertTrue(SqlLeesApi::magDatabase($this->config(), 'rt'));
        $this->assertFalse(SqlLeesApi::magDatabase($this->config(), 'users'));
        $this->assertFalse(SqlLeesApi::magDatabase($this->config(), 'anders'));
    }

    public function testGewoneVragenMogen(): void
    {
        foreach (['SELECT TOP 5 Code FROM tblOpleidingen;', "select inv_invoice_code, count(*) from rt.inv_invoice where status = 'Definitief' and id in (1, 2) group by 1",
                  'WITH a AS (SELECT 1 AS n) SELECT n FROM a', 'SELECT x AS "Invoice_id" FROM t', "SELECT * FROM t WHERE titel = 'Update; drop -- in tekst'"] as $sql) {
            $this->assertSame('', SqlLeesApi::weigering($sql), $sql);
        }
    }

    public function testSchrijvenGeheimenEnOmwegenMogenNiet(): void
    {
        foreach (['UPDATE t SET a = 1', 'DELETE FROM t', 'SELECT * INTO kopie FROM t', 'SELECT 1; DELETE FROM t', 'SELECT guid FROM tblLogins', 'SELECT Wachtwoord AS x FROM tblLogins',
                  'SELECT 1 AS a UNION SELECT * FROM tblLogins', "SELECT * FROM t IN 'c:\\\\x.mdb'", 'SELECT * FROM [;DATABASE=x.mdb].t', "SELECT pg_read_file('x')",
                  'SELECT "pg_read_file"(\'x\')', 'SELECT row_to_json(t) FROM t', "SELECT set_config('a','b',false)", 'SELECT 1 /* x */', "SELECT 'a\\\\' , 1", 'SELECT $$x$$'] as $sql) {
            $this->assertTrue(SqlLeesApi::weigering($sql) !== '', $sql);
        }
    }

    public function testGeheimeKolommenKomenNietMee(): void
    {
        $rij = SqlLeesApi::maskeer(['ID' => 1, 'guid' => 'abc', 'Password' => 'x', 'Toegangscode' => 'y', 'naam' => "caf\xE9", 'leeg_token' => null]);
        $this->assertSame('(verborgen)', $rij['guid']);
        $this->assertSame('(verborgen)', $rij['Password']);
        $this->assertSame('(verborgen)', $rij['Toegangscode']);
        $this->assertSame('café', $rij['naam']);
        $this->assertSame(null, $rij['leeg_token']);
    }

    public function testLoginUitzonderingKijktAlleenNaarHetPad(): void
    {
        $uit = ['login.php', 'default.php', 'api/test_ip_match.php'];
        $geldt = static fn(string $uri, string $script = ''): bool => LoginUitzondering::geldt(LoginUitzondering::pad($uri, $script), $uit);
        $this->assertTrue($geldt('/cma/login.php'));
        $this->assertTrue($geldt('/cma/default.php?forcelogin=J'));
        $this->assertTrue($geldt('/cma/', '/cma/default.php'), 'map-adres');
        $this->assertTrue($geldt('/cma/api/test_ip_match.php?ip=1'));
        $this->assertFalse($geldt('/cma/tools/tools_db_sync.php?x=login.php'));
        $this->assertFalse($geldt('/cma/tools/tools_db_sync.php?forcelogin=J'));
        $this->assertFalse($geldt('/cma/tools/tools_db_sync.php/login.php'), 'PATH_INFO');
        $this->assertFalse($geldt('/cma/tools/nietlogin.php'));
    }

    public function testDeBootstrapGebruiktHetPad(): void
    {
        $bron = (string) file_get_contents(dirname(__DIR__) . '/bootstrap.inc');
        $this->assertFalse(strpos($bron, "query('forcelogin'") !== false, 'forcelogin slaat niets over');
        $this->assertTrue(strpos($bron, 'LoginUitzondering::geldt($_loginPad, $_excludedPages)') !== false);
    }
}
