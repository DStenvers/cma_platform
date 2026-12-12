<?php
/**
 * SqlProcessorWriteTest — UPDATE en DELETE in de SQL-processor, de controle op lege waarden, en de optimalisatie "alleen schrijven als de
 * waarde verandert".
 *
 * Run with: php cma/tests/TestRunner.php SqlProcessorWriteTest
 *
 * 1. Lezen en schrijven van UPDATE/DELETE per dialect (op SQLite uitgevoerd).
 * 2. De validator op schrijfopdrachten: geen WHERE, een WHERE die altijd waar is, = NULL, een dubbele SET, onbekende tabel.
 * 3. Lege waarden: `WHERE id = ` (een lege PHP-variabele die in de SQL is geplakt) moet worden geweigerd, want zonder die controle kan een
 *    opdracht voor de hele tabel gelden. Een set fragmenten naar het model van de UPDATE/DELETE-teksten in een echte toepassing: aangevuld
 *    met een waarde moet het geldig zijn, met de waarde weggelaten mag het NOOIT geldig zijn. De bestaande diagnose in Database
 *    (diagnoseEmptyOperand) dient als maatstaf: alles wat die meldt, meldt de validator ook.
 * 4. SqlOptimizer::skipUnchangedRows: de regels, de uitkomst op SQLite (zelfde tabel erna, minder rijen geschreven), en SQL::processSQL.
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/StubConnection.php';
foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $__a) {
    if (is_file($__a)) { require_once $__a; break; }
}
require_once dirname(__DIR__) . '/classes/SqlProcessor.php';

use App\Library\SQL;
use Cma\Sql\SqlDelete;
use Cma\Sql\SqlExpr;
use Cma\Sql\SqlParseException;
use Cma\Sql\SqlUpdate;
use Cma\SqlProcessor;

class SqlProcessorWriteTest extends TestCase
{
    private \PDO $pdo;
    private ?string $oudeWaarde = null;

    public function setUp(): void
    {
        $this->oudeWaarde = getenv('SQL_UPDATE_SKIP_UNCHANGED') === false ? null : (string) getenv('SQL_UPDATE_SKIP_UNCHANGED');
        $this->pdo = $this->nieuweDb();
    }

    public function tearDown(): void
    {
        $this->oudeWaarde === null ? putenv('SQL_UPDATE_SKIP_UNCHANGED') : putenv('SQL_UPDATE_SKIP_UNCHANGED=' . $this->oudeWaarde);
    }

    private function nieuweDb(): \PDO
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec("
            CREATE TABLE tblKlant (ID INTEGER PRIMARY KEY, Naam TEXT, Plaats TEXT, Actief INTEGER, Korting REAL, Datum TEXT);
            INSERT INTO tblKlant VALUES (1,'Jansen','Utrecht',1,0.0,'2026-01-01'),(2,'O''Brien','Zwolle',0,5.5,'2026-02-01'),(3,'De Vries',NULL,1,NULL,NULL),(4,'Bakker','',1,2.0,'2026-01-01'),(5,'jansen','utrecht',0,5.5,NULL);
            CREATE TABLE tblOrder (ID INTEGER PRIMARY KEY, fkKlant INTEGER, Totaal REAL);
            INSERT INTO tblOrder VALUES (1,1,100.0),(2,1,50.0),(3,2,75.0),(4,3,20.0);
        ");
        return $pdo;
    }

    private function toestand(\PDO $pdo): array
    {
        return array_map('json_encode', $pdo->query('SELECT * FROM tblKlant ORDER BY ID')->fetchAll(\PDO::FETCH_ASSOC));
    }

    // ---------- 1. lezen en schrijven ----------

    public function testUpdateWordtGelezenEnPerDialectGeschreven(): void
    {
        $u = SqlProcessor::parseStatement('UPDATE tblKlant SET Naam = "x", Korting = 5 WHERE ID = 3');
        $this->assertTrue($u instanceof SqlUpdate);
        $this->assertSame(['Naam', 'Korting'], array_map(fn($s) => $s[0]->name, $u->sets));
        $this->assertSame("UPDATE [tblKlant] SET [Naam] = 'x', [Korting] = 5 WHERE [ID] = 3", SqlProcessor::render($u, 'access'));
        $this->assertSame('UPDATE "tblklant" SET "naam" = \'x\', "korting" = 5 WHERE "id" = 3', SqlProcessor::render($u, 'postgres'));
        $this->pdo->exec(SqlProcessor::render($u, 'sqlite'));
        $this->assertSame('x', $this->pdo->query('SELECT Naam FROM tblKlant WHERE ID = 3')->fetchColumn());
    }

    public function testDeleteMetEnZonderSterWordtGelezen(): void
    {
        foreach (['DELETE FROM tblKlant WHERE ID = 4', 'DELETE * FROM tblKlant WHERE ID = 4', 'delete from tblKlant where ID = 4'] as $sql) {
            $d = SqlProcessor::parseStatement($sql);
            $this->assertTrue($d instanceof SqlDelete);
            $this->assertSame('DELETE FROM [tblKlant] WHERE [ID] = 4', SqlProcessor::render($d, 'access'));
        }
        $this->pdo->exec(SqlProcessor::render(SqlProcessor::parseStatement('DELETE * FROM tblKlant WHERE Actief = False'), 'sqlite'));
        $this->assertSame(['1', '3', '4'], array_map(fn($r) => (string) $r, $this->pdo->query('SELECT ID FROM tblKlant ORDER BY ID')->fetchAll(\PDO::FETCH_COLUMN)));
    }

    public function testUpdateEnDeleteMetEenJoinInAccessEnSqlServer(): void
    {
        $u = SqlProcessor::parseStatement('UPDATE (tblKlant INNER JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant) SET tblKlant.Actief = 0 WHERE tblOrder.Totaal > 60');
        $this->assertSame('UPDATE ([tblKlant] INNER JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant]) SET [tblKlant].[Actief] = 0 WHERE [tblOrder].[Totaal] > 60', SqlProcessor::render($u, 'access'));
        $this->assertSame('UPDATE [tblKlant] SET [Actief] = 0 FROM [tblKlant] INNER JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant] WHERE [tblOrder].[Totaal] > 60', SqlProcessor::render($u, 'sqlserver'));
        $d = SqlProcessor::parseStatement('DELETE tblKlant.* FROM tblKlant INNER JOIN tblOrder ON tblKlant.ID = tblOrder.fkKlant');
        $this->assertSame('DELETE [tblKlant].* FROM ([tblKlant] INNER JOIN [tblOrder] ON [tblKlant].[ID] = [tblOrder].[fkKlant])', SqlProcessor::render($d, 'access'));
        $gooit = false;
        try { SqlProcessor::render($u, 'sqlite'); } catch (SqlParseException $e) { $gooit = true; }
        $this->assertTrue($gooit, 'een UPDATE met join kan niet voor SQLite: een duidelijke fout, geen verkeerde SQL');
    }

    public function testUpdateOpgebouwdMetHetObject(): void
    {
        $u = SqlUpdate::table('tblKlant')->set('Actief', false)->set('Naam', "O'Brien")->where(SqlExpr::eq('tblKlant.ID', 2));
        $this->assertSame("UPDATE [tblKlant] SET [Actief] = False, [Naam] = 'O''Brien' WHERE [tblKlant].[ID] = 2", SqlProcessor::render($u, 'access'));
        $this->pdo->exec(SqlProcessor::render($u, 'sqlite'));
        $this->assertSame("O'Brien", $this->pdo->query('SELECT Naam FROM tblKlant WHERE ID = 2')->fetchColumn());
        $d = SqlDelete::from('tblKlant')->where(SqlExpr::in('ID', [1, 2]));
        $this->assertSame('DELETE FROM [tblKlant] WHERE [ID] IN (1, 2)', SqlProcessor::render($d, 'access'));
    }

    public function testDatumsMetStreepjesLeesAccessZoalsAccessHetLeest(): void
    {
        $a = SqlProcessor::parseStatement('UPDATE tblKlant SET Datum = #01-02-2026# WHERE ID = 1');
        $b = SqlProcessor::parseStatement('UPDATE tblKlant SET Datum = #01/02/2026# WHERE ID = 1');
        $this->assertSame("UPDATE [tblKlant] SET [Datum] = #01/02/2026# WHERE [ID] = 1", SqlProcessor::render($a, 'access'), 'maand eerst: 2 januari, zoals Access en processSQL()');
        $this->assertSame(SqlProcessor::render($a, 'access'), SqlProcessor::render($b, 'access'));
        $c = SqlProcessor::parseStatement('UPDATE tblKlant SET Datum = #15-02-2026# WHERE ID = 1');
        $this->assertSame("UPDATE [tblKlant] SET [Datum] = #02/15/2026# WHERE [ID] = 1", SqlProcessor::render($c, 'access'), '15 kan geen maand zijn: dag eerst');
    }

    // ---------- 2. de validator op schrijfopdrachten ----------

    /** @return array<string, array{0:string[],1:string[]}> statement => [foutcodes, waarschuwingscodes] */
    private function schrijfGevallen(): array
    {
        return [
            'UPDATE t SET a = 1 WHERE id = 5' => [[], []],
            'UPDATE t SET a = 1' => [[], ['no_where']],
            'DELETE FROM t' => [[], ['no_where']],
            'DELETE * FROM t' => [[], ['no_where']],
            'UPDATE t SET a = 1 WHERE 1 = 1' => [[], ['where_always_true']],
            'UPDATE t SET a = 1 WHERE id = 5 OR 1 = 1' => [[], ['where_always_true']],
            "DELETE FROM t WHERE 'a' = 'a'" => [[], ['where_always_true']],
            'DELETE FROM t WHERE id = id' => [[], ['where_always_true']],
            'DELETE FROM t WHERE True' => [[], ['where_always_true']],
            "UPDATE t SET a = 1 WHERE name LIKE '%'" => [[], ['where_always_true']],
            'DELETE FROM t WHERE id = NULL' => [[], ['null_comparison']],
            'UPDATE t SET a = NULL WHERE id = 3' => [[], []],
            'UPDATE t SET a = 1, a = 2 WHERE id = 3' => [['duplicate_assignment'], []],
            'UPDATE t SET a = 1 WHERE z.id = 2' => [['unknown_table'], []],
            'UPDATE t SET z.a = 1 WHERE id = 2' => [['unknown_table'], []],
            'DELETE FROM t WHERE Count(*) > 1' => [['aggregate_in_where'], []],
            'UPDATE t SET a = WHERE id = 1' => [['empty_operand'], []],
            'UPDATE t SET a = 1 WHERE id = ' => [['empty_operand'], []],
            'DELETE FROM t WHERE id = AND x = 1' => [['empty_operand'], []],
            'DELETE FROM t WHERE id IN ()' => [['empty_in_list'], []],
            'UPDATE t SET WHERE id = 1' => [['syntax'], []],
            'UPDATE t WHERE id = 1' => [['syntax'], []],
            'DELETE t WHERE id = 1' => [['syntax'], []],
            'UPDATE t SET a = 1 WHERE id = 5; DROP TABLE x' => [['syntax'], []],
            'UPDATE (t INNER JOIN u ON t.i = u.i) SET t.a = u.b WHERE u.c = 1' => [[], []],
        ];
    }

    public function testDeValidatorOpSchrijfopdrachten(): void
    {
        foreach ($this->schrijfGevallen() as $sql => [$fouten, $waarschuwingen]) {
            $r = SqlProcessor::validate($sql);
            $f = array_values(array_unique(array_column($r['errors'], 'code')));
            $w = array_values(array_unique(array_column($r['warnings'], 'code')));
            sort($f);
            sort($w);
            $this->assertSame($fouten, $f, "fouten van '$sql': " . json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
            $this->assertSame($waarschuwingen, $w, "waarschuwingen van '$sql'");
            $this->assertSame($fouten === [], $r['valid'], $sql);
        }
    }

    // ---------- 3. lege waarden ----------

    /** UPDATE/DELETE-teksten naar het model van een echte toepassing: ze eindigen waar een PHP-variabele wordt geplakt. */
    private function fragmenten(): array
    {
        return [
            'update tblMessages set gelezen=true where id=',
            'update tblPO set samenwerkingsverband=',
            'UPDATE tblInventarisatie SET datDefinitief=DATE() WHERE id=',
            'update tblDeelname set toegelaten_datum=date(),toegelaten=',
            "UPDATE tblAfwezigheid SET Aanwezig=False, Opmerking='x' WHERE fkDeelname=",
            'UPDATE tblAfwezigheid SET blokVrijstelling=true, Vrijstelling=true where fkAgenda=',
            'UPDATE tblDeelname set einddatum=#01-01-1970# where fkOpleiding=',
            'UPDATE tblDeelname set EindDatum=#01-01-1970# WHERE ID=',
            'DELETE FROM tblAgendaDownloads WHERE fkAgenda=',
            'DELETE * FROM tblDocenten WHERE ID=',
            'delete from tblRooster where datum>=',
            'UPDATE tblLogins SET Actief=False WHERE fkDeelnemer <> ',
            'UPDATE tblAgenda SET PromptusID=',
            'UPDATE tblOpleidingen SET Titel=\'x\', Code=',
            'DELETE FROM tblX WHERE a=1 AND b=',
            'DELETE FROM tblX WHERE a=1 OR b>=',
            'UPDATE tblX SET a=1 WHERE (b=1 OR c=',
        ];
    }

    public function testMetEenWaardeIsHetGeldigEnZonderWaardeNooit(): void
    {
        foreach ($this->fragmenten() as $f) {
            $leeg = rtrim($f);
            $r = SqlProcessor::validate($leeg);
            $this->assertFalse($r['valid'], "ZONDER waarde mag nooit geldig zijn: '$leeg'");
            $codes = array_column($r['errors'], 'code');
            $this->assertTrue(in_array('empty_operand', $codes, true) || in_array('syntax', $codes, true), $leeg . ' => ' . json_encode($codes));
            $this->assertTrue(in_array('empty_operand', $codes, true), "'$leeg' hoort als lege waarde gemeld te worden, niet als gewone syntaxfout: " . json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        }
        foreach ($this->fragmenten() as $f) {
            $vol = rtrim($f) . ' 7' . (substr_count($f, '(') > substr_count($f, ')') ? ')' : '');
            $r = SqlProcessor::validate($vol);
            $this->assertTrue($r['valid'], "MET waarde moet geldig zijn: '$vol' => " . json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        }
    }

    public function testDeOudeDiagnoseMeldtNietsWatDeValidatorMist(): void
    {
        $rm = new ReflectionMethod('App\Library\Database', 'diagnoseEmptyOperand');
        $rm->setAccessible(true);
        $oudMeldt = 0;
        foreach (array_merge($this->fragmenten(), [
            'SELECT a FROM t WHERE id = ', 'SELECT a FROM t WHERE id IN ()', 'SELECT a FROM t WHERE fkDocent= AND fkRooster=4920', 'SELECT a FROM t WHERE (id = )',
            'SELECT a FROM t WHERE a = 1 ORDER BY', 'SELECT a FROM t WHERE x >= ORDER BY a', 'SELECT a FROM t WHERE x < )', 'DELETE FROM t WHERE x = ;',
        ]) as $sql) {
            $oud = $rm->invoke(null, rtrim($sql)) !== '';
            if ($oud) {
                $oudMeldt++;
                $codes = array_column(SqlProcessor::validate(rtrim($sql))['errors'], 'code');
                $this->assertTrue(in_array('empty_operand', $codes, true) || in_array('empty_in_list', $codes, true), "de oude diagnose meldt '$sql', de validator niet: " . json_encode($codes));
            }
        }
        $this->assertGreaterThan(15, $oudMeldt, 'de vergelijking toetst echt iets');
    }

    public function testEenLegeTekstOfNullIsGeenLegeWaarde(): void
    {
        foreach (["UPDATE t SET a = '' WHERE id = 5", 'UPDATE t SET a = NULL WHERE id = 5', "SELECT a FROM t WHERE b = ''", 'SELECT a FROM t WHERE b IS NULL', 'UPDATE t SET a = 0 WHERE id = 0'] as $sql) {
            $this->assertTrue(SqlProcessor::validate($sql)['valid'], $sql . ': een uitdrukkelijke lege tekst, NULL of 0 is een waarde');
        }
    }

    public function testEenOpdrachtMetEenNietIngevuldeVariabeleWordtGeweigerd(): void
    {
        $r = SqlProcessor::validate('DELETE FROM $tabel WHERE $veld = 7');
        $this->assertFalse($r['valid']);
        $this->assertStringContainsString('PHP-variabele', $r['errors'][0]['message']);
    }

    public function testLegeWaardeKostGeenRijenMeerDanDeOpdrachtZelf(): void
    {
        // de beveiliging in de praktijk: een opdracht met een lege waarde komt nooit bij de database
        $voor = $this->toestand($this->pdo);
        foreach (['DELETE FROM tblKlant WHERE ID = ', 'UPDATE tblKlant SET Actief = 0 WHERE ID = ', 'DELETE FROM tblKlant WHERE Plaats = AND ID > 0'] as $sql) {
            $r = SqlProcessor::validate($sql, 'sqlite', $this->pdo, 'access');
            $this->assertFalse($r['valid']);
            $this->assertNull($r['sql'], 'er komt geen uitgeschreven SQL om uit te voeren: ' . $sql);
        }
        $this->assertSame($voor, $this->toestand($this->pdo));
    }

    // ---------- 4. alleen schrijven als de waarde verandert ----------

    private function guard(string $sql, string $dialect = 'access'): string
    {
        return SqlProcessor::render(SqlProcessor::skipUnchangedRows(SqlProcessor::parseStatement($sql), $dialect), $dialect);
    }

    public function testGetalDatumEnBooleanKrijgenDeControleMetNull(): void
    {
        $this->assertSame('UPDATE [t] SET [a] = 1 WHERE [id] = 5 AND ([a] <> 1 OR [a] IS NULL)', $this->guard('UPDATE t SET a = 1 WHERE id = 5'));
        $this->assertSame('UPDATE [t] SET [a] = -3 WHERE [id] = 5 AND ([a] <> -3 OR [a] IS NULL)', $this->guard('UPDATE t SET a = -3 WHERE id = 5'));
        $this->assertSame('UPDATE [t] SET [d] = #02/01/2026# WHERE [id] = 5 AND ([d] <> #02/01/2026# OR [d] IS NULL)', $this->guard('UPDATE t SET d = #02/01/2026# WHERE id = 5'));
        $this->assertStringContainsString('AND ([b] <> True OR [b] IS NULL)', $this->guard('UPDATE t SET b = True WHERE id = 5'));
    }

    public function testNaarNullZettenVraagtOmIsNotNull(): void
    {
        $this->assertSame('UPDATE [t] SET [a] = NULL WHERE [id] = 5 AND [a] IS NOT NULL', $this->guard('UPDATE t SET a = NULL WHERE id = 5'));
    }

    public function testZonderWhereKomtDeControleAlleen(): void
    {
        $this->assertSame('UPDATE [t] SET [a] = 1 WHERE ([a] <> 1 OR [a] IS NULL)', $this->guard('UPDATE t SET a = 1'));
    }

    public function testEenBestaandeOrInDeWhereKrijgtHaakjes(): void
    {
        $this->assertSame('UPDATE [t] SET [a] = 1 WHERE ([id] = 5 OR [id] = 6) AND ([a] <> 1 OR [a] IS NULL)', $this->guard('UPDATE t SET a = 1 WHERE id = 5 OR id = 6'));
    }

    public function testMeerdereKolommenWordenAllenOnveranderdGecontroleerd(): void
    {
        $sql = $this->guard('UPDATE t SET a = 1, b = NULL, c = 5 WHERE id = 5');
        $this->assertSame('UPDATE [t] SET [a] = 1, [b] = NULL, [c] = 5 WHERE [id] = 5 AND (([a] <> 1 OR [a] IS NULL) OR [b] IS NOT NULL OR ([c] <> 5 OR [c] IS NULL))', $sql);
    }

    public function testEenWaardeDieAltijdKanVeranderenLaatDeOpdrachtOngemoeid(): void
    {
        foreach (['UPDATE t SET a = a + 1 WHERE id = 5', 'UPDATE t SET a = b WHERE id = 5', 'UPDATE t SET a = @p WHERE id = 5', 'UPDATE t SET a = Now() WHERE id = 5',
                  'UPDATE t SET a = 1, b = b + 1 WHERE id = 5', "UPDATE t SET a = (SELECT x FROM u WHERE u.i = t.i) WHERE id = 5"] as $sql) {
            $this->assertSame(SqlProcessor::render(SqlProcessor::parseStatement($sql), 'access'), $this->guard($sql), $sql);
        }
    }

    public function testTekstOnderscheidtHoofdlettersPerDialect(): void
    {
        $this->assertStringContainsString("AND (StrComp([b], 'ABC', 0) <> 0 OR [b] IS NULL)", $this->guard("UPDATE t SET b = 'ABC' WHERE id = 5", 'access'), 'Access: = en <> negeren hoofdletters, StrComp binair niet');
        $this->assertStringContainsString("AND ([b] <> 'ABC' OR [b] IS NULL)", $this->guard("UPDATE t SET b = 'ABC' WHERE id = 5", 'sqlite'));
        $this->assertStringContainsString("AND (\"b\" <> 'ABC' OR \"b\" IS NULL)", $this->guard("UPDATE t SET b = 'ABC' WHERE id = 5", 'postgres'));
        $this->assertStringNotContainsString('AND', explode('WHERE', $this->guard("UPDATE t SET b = 'ABC' WHERE id = 5", 'sqlserver'))[1], 'SQL Server: collatie bepaalt het, dus niet aanraken');
        $this->assertStringContainsString("([b] <> '123' OR [b] IS NULL)", $this->guard("UPDATE t SET b = '123' WHERE id = 5", 'sqlserver'), 'zonder letters speelt hoofdlettergevoeligheid niet');
        $this->assertSame(SqlProcessor::render(SqlProcessor::parseStatement("UPDATE t SET b = 'ab ' WHERE id = 5"), 'access'), $this->guard("UPDATE t SET b = 'ab ' WHERE id = 5"), 'spaties aan het eind worden genegeerd: niet aanraken');
        $this->assertStringContainsString("(StrComp([b], '', 0) <> 0 OR [b] IS NULL)", $this->guard("UPDATE t SET b = '' WHERE id = 5"), 'een lege tekst is een waarde, geen NULL');
        $this->assertStringContainsString("([b] <> '' OR [b] IS NULL)", $this->guard("UPDATE t SET b = '' WHERE id = 5", 'sqlite'), 'een lege tekst is een waarde, geen NULL');
    }

    /**
     * Tekst zonder letters op een getalkolom: `SET id = '91'` zet Access in de SET zelf om, maar `[id] <> '91'` in de WHERE is een
     * typefout (-3030 "Gegevenstypen komen niet overeen in criteriumexpressie") en de hele UPDATE mislukte (mijnRINO, voordracht
     * opslaan: praktijkinstelling_id). In Access gaat elke tekstwaarde daarom via StrComp, dat de kolom eerst tekst maakt.
     */
    public function testTekstZonderLettersInAccessViaStrComp(): void
    {
        $sql = $this->guard("UPDATE t SET id_num = '91' WHERE code LIKE '%abc%'", 'access');
        $this->assertStringContainsString("(StrComp([id_num], '91', 0) <> 0 OR [id_num] IS NULL)", $sql, 'Access: geen kale <> tussen een kolom en tekst');
        $this->assertStringNotContainsString("[id_num] <> '91'", $sql);
        $this->assertStringContainsString("([b] <> '123' OR [b] IS NULL)", $this->guard("UPDATE t SET b = '123' WHERE id = 5", 'sqlite'), 'andere dialecten ongewijzigd');
    }

    public function testTweeKeerToepassenVoegtNietsToe(): void
    {
        $een = SqlProcessor::skipUnchangedRows(SqlProcessor::parseStatement('UPDATE t SET a = 1 WHERE id = 5'));
        $twee = SqlProcessor::skipUnchangedRows($een);
        $this->assertSame(SqlProcessor::render($een, 'access'), SqlProcessor::render($twee, 'access'));
    }

    public function testHetOrigineelBlijftStaan(): void
    {
        $u = SqlProcessor::parseStatement('UPDATE t SET a = 1 WHERE id = 5');
        $voor = serialize($u);
        SqlProcessor::skipUnchangedRows($u);
        $this->assertSame($voor, serialize($u));
    }

    /** Dezelfde opdracht met en zonder de controle op twee kopieën van de database. @return array{0:array,1:array,2:int,3:int} */
    private function metEnZonder(string $sql): array
    {
        $a = $this->nieuweDb();
        $b = $this->nieuweDb();
        $zonder = $a->exec(SqlProcessor::render(SqlProcessor::parseStatement($sql), 'sqlite'));
        $met = $b->exec($this->guard($sql, 'sqlite'));
        return [$this->toestand($a), $this->toestand($b), (int) $zonder, (int) $met];
    }

    public function testDeTabelIsErnaGelijkEnErWordenMinderRijenGeschreven(): void
    {
        $gevallen = [
            'UPDATE tblKlant SET Actief = 1',
            'UPDATE tblKlant SET Actief = 1 WHERE ID <= 3',
            'UPDATE tblKlant SET Korting = 5.5',
            'UPDATE tblKlant SET Korting = NULL',
            "UPDATE tblKlant SET Plaats = 'Utrecht'",
            "UPDATE tblKlant SET Plaats = 'UTRECHT'",
            "UPDATE tblKlant SET Plaats = ''",
            "UPDATE tblKlant SET Datum = '2026-01-01'",
            "UPDATE tblKlant SET Naam = 'Jansen', Actief = 1 WHERE Naam LIKE '%ansen'",
            'UPDATE tblKlant SET Korting = 2.0, Actief = 1',
            'UPDATE tblKlant SET Korting = Korting + 1 WHERE ID < 3',
        ];
        foreach ($gevallen as $sql) {
            [$zonder, $met, $nZonder, $nMet] = $this->metEnZonder($sql);
            $this->assertSame($zonder, $met, "zelfde tabel erna: $sql");
            $this->assertTrue($nMet <= $nZonder, "niet meer rijen geschreven: $sql ($nMet <= $nZonder)");
        }
        [, , $nZonder, $nMet] = $this->metEnZonder('UPDATE tblKlant SET Actief = 1');
        $this->assertSame([5, 2], [$nZonder, $nMet], 'Actief = 1: drie rijen hadden dat al');
        [, , $nZonder, $nMet] = $this->metEnZonder('UPDATE tblKlant SET Korting = NULL');
        $this->assertSame([5, 4], [$nZonder, $nMet], 'één rij had Korting al NULL');
        [$zonder, $met] = $this->metEnZonder("UPDATE tblKlant SET Plaats = 'UTRECHT'");
        $this->assertSame($zonder, $met, 'hoofdletterwijziging utrecht -> UTRECHT telt in SQLite als wijziging');
    }

    public function testEenNullKolomWordtGewoonBijgewerkt(): void
    {
        [$zonder, $met] = $this->metEnZonder("UPDATE tblKlant SET Plaats = 'Delft' WHERE ID = 3");
        $this->assertSame($zonder, $met);
        $this->assertStringContainsString('"Plaats":"Delft"', implode('', $met), 'de NULL-kolom is bijgewerkt: var <> nieuw alleen had dat gemist');
    }

    // ---------- SQL::processSQL ----------

    private function zetSkip(?string $v): void
    {
        $v === null ? putenv('SQL_UPDATE_SKIP_UNCHANGED') : putenv('SQL_UPDATE_SKIP_UNCHANGED=' . $v);
    }

    public function testProcessSqlVoegtAltijdDeControleToe(): void
    {
        $conn = StubConnection::create();
        $conn->setDriverName('odbc');
        $uit = SQL::processSQL($conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID = 5');
        $select = SQL::processSQL($conn, 'SELECT a FROM t WHERE a = 1');
        $kapot = SQL::processSQL($conn, 'UPDATE tblKlant SET Actief = WHERE ID = 5');
        $this->zetSkip(null);
        $this->assertStringContainsString('AND ([Actief] <> 1 OR [Actief] IS NULL)', $uit);
        $this->assertStringNotContainsString('IS NULL', $select, 'alleen UPDATE');
        $this->assertStringContainsString('Actief = WHERE', $kapot, 'wat de processor niet leest blijft zoals het was');
    }

    public function testProcessSqlOpSqliteGeeftDezelfdeTabelErna(): void
    {
        foreach (['UPDATE tblKlant SET Actief = 1', "UPDATE tblKlant SET Plaats = 'Utrecht' WHERE ID > 1", 'UPDATE tblKlant SET Korting = NULL WHERE Actief = True'] as $sql) {
            $a = $this->nieuweDb();
            $b = $this->nieuweDb();
            $this->zetSkip(null);
            $a->exec(SQL::processSQL($a, $sql));
            $this->zetSkip('1');
            $b->exec(SQL::processSQL($b, $sql));
            $this->zetSkip(null);
            $this->assertSame($this->toestand($a), $this->toestand($b), $sql);
        }
    }

    // ---------- opslaan zonder wijziging ----------

    public function testDeTelqueryHoortAlleenBijEenUpdateMetDeControle(): void
    {
        $conn = $this->nieuweDb();
        $tel = SQL::unchangedUpdateCountSql($conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID = 1');
        $this->assertSame(1, (int) $conn->query((string) $tel)->fetchColumn(), 'de rij die al zo staat telt mee');
        $tel = SQL::unchangedUpdateCountSql($conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID = 999');
        $this->assertSame(0, (int) $conn->query((string) $tel)->fetchColumn(), 'een rij die niet bestaat blijft 0');
        $this->assertNull(SQL::unchangedUpdateCountSql($conn, 'UPDATE tblKlant SET Korting = Korting + 1 WHERE ID = 1'), 'zonder controle geen telling');
        $this->assertNull(SQL::unchangedUpdateCountSql($conn, 'DELETE FROM tblKlant WHERE ID = 999'));
        $this->assertNull(SQL::unchangedUpdateCountSql($conn, 'SELECT * FROM tblKlant'));
    }

    public function testOpslaanZonderWijzigingTeltAlsGelukt(): void
    {
        $conn = $this->nieuweDb();
        $m = new ReflectionMethod('App\Library\Database', 'executeOn');
        $this->assertSame(1, $m->invoke(null, $conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID = 1'), 'niets veranderd: de aangesproken rij');
        $this->assertSame(1, $m->invoke(null, $conn, "UPDATE tblKlant SET Naam = 'Jansen', Actief = 1 WHERE ID = ?", [1]), 'met een parameter in de WHERE');
        $this->assertSame(0, $m->invoke(null, $conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID = 999'), 'geen rij: 0');
        $this->assertSame(3, $m->invoke(null, $conn, 'UPDATE tblKlant SET Actief = 1 WHERE ID IN (2, 5, 1)') + 1, 'iets veranderd: het aantal gewijzigde rijen (2)');
        $this->assertSame(1, $m->invoke(null, $conn, 'UPDATE tblKlant SET Actief = 0 WHERE ID = 1'), 'een echte wijziging');
    }

    // ---------- de echte bronnen van een toepassing (alleen als ze er zijn) ----------

    public function testAlleUpdateEnDeleteTekstenUitEenEchteToepassing(): void
    {
        $roots = array_filter([getenv('CMA_SQL_SOURCE_DIR') ?: '', dirname(__DIR__, 3) . '/adam/mijnrino_php/src', dirname(__DIR__, 3) . '/adam/mijnrino_php']);
        $root = '';
        foreach ($roots as $r) {
            if (is_dir($r)) { $root = $r; break; }
        }
        if ($root === '') {
            $this->markTestSkipped('zet CMA_SQL_SOURCE_DIR op de map met PHP-bronnen met UPDATE/DELETE-teksten');
        }
        $frag = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = (string) $f;
            if (!preg_match('/\.(php|inc)$/', $p) || preg_match('#/(vendor|node_modules|\.tests|\.deprecated|tests|\.git)/#', $p)) {
                continue;
            }
            if (substr_count($p, '/') > substr_count($root, '/') + 3) {
                continue;
            }
            if (preg_match_all('/(["\'])\s*((?:UPDATE|DELETE(?:\s+\*)?\s+FROM|update|delete(?:\s+\*)?\s+from)\s[^"\'\r\n]{6,300}?)\1/', (string) @file_get_contents($p), $m)) {
                foreach ($m[2] as $x) {
                    $frag[strtolower(preg_replace('/\s+/', ' ', $x))] = trim(preg_replace('/\s+/', ' ', $x));
                }
            }
        }
        $this->assertGreaterThan(20, count($frag), 'te weinig UPDATE/DELETE-teksten gevonden om iets te toetsen');
        $rm = new ReflectionMethod('App\Library\Database', 'diagnoseEmptyOperand');
        $rm->setAccessible(true);
        $opOperator = 0;
        $gemeld = 0;
        $oudGemeld = 0;
        $gemist = [];
        foreach ($frag as $f) {
            if (!preg_match('/(=|<>|<=|>=|<|>)\s*$/', $f)) {
                continue;
            }
            $opOperator++;
            $r = SqlProcessor::validate($f);
            $this->assertFalse($r['valid'], "ZONDER waarde mag nooit geldig zijn: '$f'");
            $codes = array_column($r['errors'], 'code');
            $nieuw = in_array('empty_operand', $codes, true);
            $gemeld += $nieuw ? 1 : 0;
            $oud = $rm->invoke(null, $f) !== '';
            $oudGemeld += $oud ? 1 : 0;
            // is het een echte SQL-tekst (geen PHP-variabele, geen halve zin), dan meldt de validator alles wat de oude diagnose meldt
            if ($oud && !$nieuw && strpos($f, '$') === false && preg_match('/^(UPDATE|DELETE)\b.*\b(SET|FROM)\b/i', $f)) {
                $gemist[] = $f . ' => ' . json_encode($codes);
            }
        }
        $this->assertSame([], $gemist, 'de oude diagnose meldt, de validator niet');
        $this->assertGreaterThan(50, $opOperator, 'genoeg fragmenten die op een operator eindigen');
        $this->assertTrue($gemeld >= (int) floor($opOperator * 0.95), "van $opOperator lege waarden meldt de validator er $gemeld, de oude diagnose $oudGemeld");
    }
}
