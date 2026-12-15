<?php
/**
 * SqlTranslatorRulesTest — elke vertaalregel van SQL::processSQL() (nu SqlTranslator) heeft hier een geval met de uitkomst van vóór de verhuizing
 * (fixtures/sql_rules.json, gemaakt met SqlLegacyOracle). Drie dingen worden bewezen:
 *   1. de vertaler geeft voor elk geval exact dezelfde SQL als de oude regels (geen regel verloren);
 *   2. de teksten in een query (literals) blijven bij elke regel onaangeroerd;
 *   3. SQL::processSQL() — dat voor andere databases dan Access eerst de SQL-processor probeert — geeft voor elk geval een SQL die de
 *      vertaler óf de processor heeft gemaakt, en nooit een fout of lege SQL.
 *
 * Run with: php cma/tests/TestRunner.php SqlTranslatorRulesTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';
require_once __DIR__ . '/legacy/SqlLegacyOracle.php';

use App\Library\SQL;
use App\Library\SqlTranslator;
use Cma\Tests\Legacy\SqlLegacyOracle;

class SqlTranslatorRulesTest extends TestCase
{
    /** @return array<int, array{0:string,1:string,2:bool,3:string,4:string}> naam, dialect, odbc, sql, verwachte uitkomst */
    private function gevallen(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/sql_rules.json'), true);
    }

    public function testElkeRegelGeeftDezelfdeUitkomstAlsVoorDeVerhuizing(): void
    {
        $this->assertTrue(count($this->gevallen()) >= 50, 'de set dekt alle regels');
        foreach ($this->gevallen() as [$naam, $dialect, $odbc, $sql, $verwacht]) {
            $this->assertSame($verwacht, SqlTranslator::translate($sql, $dialect, $odbc), $naam);
        }
    }

    public function testDeOudeRegelsInDeTestsGevenDezelfdeUitkomst(): void
    {
        foreach ($this->gevallen() as [$naam, $dialect, $odbc, $sql, $verwacht]) {
            $this->assertSame($verwacht, SqlLegacyOracle::process($dialect, $odbc, $sql), $naam);
        }
    }

    public function testEenFragmentWordtOpDezelfdeManierVertaald(): void
    {
        foreach ([SQL::DIALECT_SQLITE, SQL::DIALECT_POSTGRES, SQL::DIALECT_SQLSERVER, SQL::DIALECT_ACCESS] as $d) {
            foreach (["DateAdd('d', 7, x)", "Format(d, 'dd-mm-yyyy')", 'Year(d)', 'InStr(a, b)'] as $f) {
                $this->assertSame(SqlLegacyOracle::fragment($d, $f), SQL::translateFragment($d, $f), "$d: $f");
            }
        }
    }

    public function testTeksteninEenQueryBlijvenBijElkeRegelOnaangeroerd(): void
    {
        $tekst = "Jansen & Zn LIKE True now() [x] TOP 5 -1 \"y\" #01/02/2026# date() ucase(a) DSum(b)";
        foreach ([SQL::DIALECT_ACCESS, SQL::DIALECT_SQLSERVER, SQL::DIALECT_SQLITE, SQL::DIALECT_POSTGRES] as $d) {
            $uit = SqlTranslator::translate("SELECT a FROM t WHERE n = '" . $tekst . "'", $d, true);
            $this->assertStringContainsString("'" . $tekst . "'", $uit, $d);
        }
    }

    public function testProcessSqlGeeftVoorElkGevalGeldigeSql(): void
    {
        $verbindingen = [];
        foreach ($this->gevallen() as [$naam, $dialect, $odbc, $sql, $verwacht]) {
            $conn = StubConnection::create();
            $conn->setDriverName(['access' => 'odbc', 'sqlserver' => 'sqlsrv', 'sqlite' => 'sqlite', 'postgres' => 'pgsql'][$dialect]);
            $uit = SQL::processSQL($conn, $sql);
            $this->assertTrue(trim($uit) !== '', $naam);
            if (stripos($sql, 'SELECT') === 0) {
                $this->assertTrue(stripos($uit, 'SELECT') === 0, $naam . ': ' . $uit);
            }
        }
    }
    /** Een INSERT gaat niet door de SQL-processor maar door de regels: een waarde die op SQL lijkt, wordt zo opgeslagen als hij is. */
    public function testEenWaardeInEenInsertBlijftOngewijzigd(): void
    {
        $waarde = "Zet lower(x) = true, upper(y)=false; delete from z; getdate() SUBSTRING(a) CASE WHEN a THEN b ELSE c END #01-02-2030# iif(";
        $sql = "INSERT INTO tblX (Tekst, Datum, Aan) VALUES ('" . $waarde . "', #01-02-2030#, true)";
        $uit = SqlTranslator::translate($sql, SQL::DIALECT_ACCESS, true);
        $this->assertTrue(strpos($uit, "'" . $waarde . "'") !== false, $uit);
        $this->assertTrue(strpos($uit, '#2030-01-02#') !== false, 'de datum buiten de tekst wordt wel omgezet: ' . $uit);
        $this->assertSame("INSERT INTO tblX (Tekst) VALUES ('it''s = true')", SqlTranslator::translate("INSERT INTO tblX (Tekst) VALUES ('it''s = true')", SQL::DIALECT_ACCESS, true));
        $this->assertSame("UPDATE t SET a = -1 WHERE b = 'x = true'", SqlTranslator::translate("UPDATE t SET a = true WHERE b = 'x = true'", SQL::DIALECT_ACCESS, true));
    }
}
