<?php
/**
 * ExterneDatabasePostgresTest — een externe PostgreSQL-database (alleen lezen) als verbinding in databases.json.
 *
 *  - de DSN met [env:NAAM] voor de geheimen, en een search_path voor het schema;
 *  - de SQL die de rapportontwerper maakt komt als PostgreSQL bij die verbinding aan (SQL::processSQL);
 *  - "readonly": de SQL-tool weigert alles behalve SELECT, de backup-tool laat de verbinding weg;
 *  - het schema van databases.json kent "postgresql" en "readonly".
 *
 * Run with: php cma/tests/TestRunner.php ExterneDatabasePostgresTest
 */

require_once __DIR__ . '/TestRunner.php';
foreach ([dirname(__DIR__, 2) . '/vendor/autoload.php', dirname(__DIR__) . '/vendor/autoload.php'] as $__a) {
    if (is_file($__a)) { require_once $__a; break; }
}

use App\Library\Database;
use App\Library\SQL;

class ExterneDatabasePostgresTest extends TestCase
{
    public function testDeDsnNeemtGeheimenUitDeOmgeving(): void
    {
        putenv('TEST_PG_HOST=db.example.org');
        putenv('TEST_PG_PASSWORD=geheim');
        $dsn = Database::dsnFromConfigEntry([
            'name' => 'rt',
            'connectionString' => "pgsql:host=[env:TEST_PG_HOST];port=5432;dbname=rino;user=lezer;password=[env:TEST_PG_PASSWORD];options='--search_path=stb_view_rino_rt'",
        ], sys_get_temp_dir());
        $this->assertEquals("pgsql:host=db.example.org;port=5432;dbname=rino;user=lezer;password=geheim;options='--search_path=stb_view_rino_rt'", $dsn);
        putenv('TEST_PG_HOST');
        putenv('TEST_PG_PASSWORD');
    }

    public function testDeSqlKomtAlsPostgresqlAan(): void
    {
        $uit = SQL::processSQL('pgsql:host=x;dbname=y', "SELECT [ID], [Naam] AS [n] FROM [train_group] WHERE [Naam] LIKE 'a%' AND [Datum] >= #2026-01-01# ORDER BY [Naam]");
        $this->assertStringContainsString('"id"', $uit, 'identifiers tussen aanhalingstekens, kleine letters');
        $this->assertStringContainsString('ILIKE', $uit);
        $this->assertStringContainsString("'2026-01-01'", $uit, 'een ISO-datum in plaats van #...#');
        $this->assertStringNotContainsString('[', $uit);
    }

    public function testHetSchemaKentPostgresqlEnReadonly(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/config/schema/databases.schema.json'), true);
        $props = $schema['properties']['databases']['items']['properties'];
        $this->assertTrue(in_array('postgresql', $props['type']['enum'], true));
        $this->assertTrue(isset($props['readonly']) && $props['readonly']['type'] === 'boolean');
    }

    public function testDeToolsRespecterenReadonly(): void
    {
        $query = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_query.php');
        $this->assertStringContainsString('ConfigLoader::isReadOnly($iDatabase)', $query);
        $this->assertStringContainsString('Deze database is alleen-lezen', $query);
        $this->assertStringContainsString("preg_match('/^\\s*with\\b/i'", $query, 'WITH ... SELECT is een leesquery');
        $backup = (string) file_get_contents(dirname(__DIR__) . '/tools/tools_backup.php');
        $this->assertStringContainsString("!empty(\$db['readonly'])", $backup);
    }

    public function testDeSchemahelperKentPostgresql(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/SchemaHelper.php');
        foreach (['getTables', 'getColumns', 'getPrimaryKeys'] as $functie) {
            $begin = strpos($src, 'function ' . $functie . '(');
            $volgende = strpos($src, "\n    public static function", $begin + 10);
            $blok = substr($src, $begin, ($volgende === false ? strlen($src) : $volgende) - $begin);
            $this->assertStringContainsString("'postgresql'", $blok, $functie . ' heeft een postgresql-tak');
        }
    }

    public function testDeFoutmeldingToontGeenWachtwoord(): void
    {
        $pad = array_values(array_filter([dirname(__DIR__, 2) . '/src/helpers/Database.php', dirname(__DIR__, 2) . '/vendor/stenversonline/platform/src/helpers/Database.php'], 'is_file'))[0] ?? '';
        $src = $pad !== '' ? (string) file_get_contents($pad) : '';
        $this->assertStringContainsString("preg_replace('/(password|pwd)=[^;]*/i', '\$1=***', \$dsn)", $src);
    }

    public function testDeSqlToolOpentEenExtraVerbindingOnderZijnNaam(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/classes/CmaRepository.php');
        $this->assertStringContainsString("self::\$lastConnectionDebug['result'] = 'named: '", $src);
    }
}
