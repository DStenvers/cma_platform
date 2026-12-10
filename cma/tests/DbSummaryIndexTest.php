<?php
/**
 * Database-structuurtool: velden vooraan in een index staan met een * in de kolomlijst, onder de tabel staat een lijst met de indexen
 * (op veldnaam, dubbele in rood) en de relaties, en de beschrijving van een kolom toont geen buffer-rommel meer.
 *
 * Run with: php cma/tests/TestRunner.php DbSummaryIndexTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/tools/dbsummary_helpers.php';

require_once dirname(__DIR__) . '/classes/Services/IndexAdvisor.php';
require_once dirname(__DIR__) . '/classes/Services/RelatieLezer.php';

use Cma\Services\IndexAdvisor;
use Cma\Services\RelatieLezer;

class DbSummaryIndexTest extends TestCase
{
    private function indexen(): array
    {
        return [
            ['name' => 'PrimaryKey', 'columns' => ['ID'], 'primary' => true],
            ['name' => 'login', 'columns' => ['userLogin', 'userPassword'], 'primary' => false],
        ];
    }

    public function testAlleenHetEersteVeldVanEenIndexIsKopkolom(): void
    {
        $this->assertSame(['id' => true, 'userlogin' => true], dbsummary_index_kopkolommen($this->indexen()));
    }

    public function testKolomnaamKrijgtEenSterAlsHijVooraanStaat(): void
    {
        $kop = dbsummary_index_kopkolommen($this->indexen());
        $this->assertSame('<span class="db-kop-ster" title="Staat vooraan in een index">*</span> userLogin', dbsummary_kolomnaam('userLogin', $kop));
        $this->assertSame('userPassword', dbsummary_kolomnaam('userPassword', $kop));
    }

    public function testIndexlijst(): void
    {
        $html = dbsummary_indexlijst($this->indexen());
        $this->assertTrue(str_contains($html, '<td>login</td><td>userLogin, userPassword</td>'));
        $this->assertTrue(str_contains($html, 'primaire sleutel'));
        $this->assertTrue(str_contains(dbsummary_indexlijst([]), 'Geen indexen'));
        $this->assertTrue(str_contains(dbsummary_indexlijst(null), 'niet te lezen'));
    }

    /** Zoals tblCMAMonitoring op 10 december 2026: idx_ (platform, 9.5.0) naast de oudere namen op dezelfde velden, en mon_desc op ID. */
    private function monitoring(): array
    {
        return [
            ['name' => 'PK_Monitoring', 'columns' => ['ID'], 'primary' => true, 'unique' => true],
            ['name' => 'idx_CMAMonitoring_Actie', 'columns' => ['Actie'], 'primary' => false, 'unique' => false],
            ['name' => 'idx_CMAMonitoring_datestamp', 'columns' => ['DATESTAMP'], 'primary' => false, 'unique' => false],
            ['name' => 'idx_CMAMonitoring_Username', 'columns' => ['Username'], 'primary' => false, 'unique' => false],
            ['name' => 'mon_desc', 'columns' => ['ID'], 'primary' => false, 'unique' => false],
            ['name' => 'tblCMAMonitoring_dat', 'columns' => ['DATESTAMP'], 'primary' => false, 'unique' => false],
            ['name' => 'tblCMAMonitoring_form', 'columns' => ['Formname'], 'primary' => false, 'unique' => false],
            ['name' => 'tblCMAMonitoring_user', 'columns' => ['username'], 'primary' => false, 'unique' => false],
        ];
    }

    public function testDubbeleIndexen(): void
    {
        $this->assertSame(['mon_desc' => 'PK_Monitoring', 'tblCMAMonitoring_dat' => 'idx_CMAMonitoring_datestamp',
            'tblCMAMonitoring_user' => 'idx_CMAMonitoring_Username'], IndexAdvisor::dubbeleIndexen($this->monitoring()));
        // Een unieke index blijft boven een gewone; de index van een relatie (niet los te verwijderen) gaat voor alles behalve de primaire sleutel.
        $uniek = [['name' => 'idx_a', 'columns' => ['A'], 'unique' => false], ['name' => 'u_a', 'columns' => ['A'], 'unique' => true]];
        $this->assertSame(['idx_a' => 'u_a'], IndexAdvisor::dubbeleIndexen($uniek));
        $this->assertSame(['u_a' => 'rel_a'], IndexAdvisor::dubbeleIndexen([$uniek[1], ['name' => 'rel_a', 'columns' => ['A']]], ['REL_A']));
        // Andere volgorde of een veld meer is geen dubbele index.
        $this->assertSame([], IndexAdvisor::dubbeleIndexen([['name' => 'x', 'columns' => ['A', 'B']], ['name' => 'y', 'columns' => ['B', 'A']], ['name' => 'z', 'columns' => ['A']]]));
    }

    public function testIndexlijstOpVeldnaamEnDubbeleInRood(): void
    {
        $html = dbsummary_indexlijst($this->monitoring(), IndexAdvisor::dubbeleIndexen($this->monitoring()));
        preg_match_all('/<tr[^>]*><td>([^<]+)<\/td>/', $html, $m);
        $this->assertSame(['idx_CMAMonitoring_Actie', 'idx_CMAMonitoring_datestamp', 'tblCMAMonitoring_dat', 'tblCMAMonitoring_form', 'mon_desc',
            'PK_Monitoring', 'idx_CMAMonitoring_Username', 'tblCMAMonitoring_user'], $m[1], 'op veldnaam (Actie, DATESTAMP, Formname, ID, Username), dan op naam');
        $this->assertSame(3, substr_count($html, 'class="db-index-dubbel"'));
        $this->assertStringContainsString('<tr class="db-index-dubbel"><td>mon_desc</td><td>ID</td><td>dubbel: zelfde velden als PK_Monitoring</td>', $html);
        $this->assertStringContainsString('<td>PK_Monitoring</td><td>ID</td><td>primaire sleutel</td>', $html);
    }

    public function testRelatiesUitDao(): void
    {
        $r = RelatieLezer::leesAccessRegels(["afwezigheid_deelname|tblDeelname|tblAfwezigheid|ID>fkDeelname|4096\r", 'agenda_blok|tblBlokken|tblAgenda|ID>fkBlok|2', 'rommel']);
        $this->assertCount(2, $r);
        $this->assertSame(['naam' => 'afwezigheid_deelname', 'tabel' => 'tblDeelname', 'vreemdeTabel' => 'tblAfwezigheid', 'velden' => [['ID', 'fkDeelname']],
            'afgedwongen' => true, 'cascadeBijwerken' => false, 'cascadeVerwijderen' => true], $r[0]);
        $this->assertFalse($r[1]['afgedwongen'], 'attribuut 2 = niet afgedwongen');
        $this->assertNull(RelatieLezer::leesAccessRegels(['FOUT|geen DAO']));
    }

    public function testRelatielijstBeideKanten(): void
    {
        $r = RelatieLezer::leesAccessRegels(['afwezigheid_deelname|tblDeelname|tblAfwezigheid|ID>fkDeelname|4096', 'deelname_opl|tblOpleidingen|tblDeelname|ID>fkOpleiding|2']);
        $html = dbsummary_relatielijst($r, 'tblDeelname');
        $this->assertStringContainsString('<tr><td>fkOpleiding</td><td>verwijst naar</td><td><a href="#db-tabel-tblopleidingen">tblOpleidingen</a>.ID</td><td>niet afgedwongen</td></tr>', $html);
        $this->assertStringContainsString('<tr><td>ID</td><td>gebruikt door</td><td><a href="#db-tabel-tblafwezigheid">tblAfwezigheid</a>.fkDeelname</td><td>referentiële integriteit, trapsgewijs verwijderen</td></tr>', $html);
        $this->assertTrue(strpos($html, 'fkOpleiding') < strpos($html, '<td>ID</td>'), 'op veldnaam');
        $this->assertStringContainsString('Geen relaties', dbsummary_relatielijst($r, 'tblLos'));
        $this->assertSame('', dbsummary_relatielijst(null, 'tblDeelname'), 'niet ondersteund: per tabel niets');
        $this->assertSame('db-tabel-tbl_met_spatie', dbsummary_tabel_anker('tbl Met Spatie'));
    }

    public function testRelatiesUitSqlite(): void
    {
        $this->requireExtensions('pdo_sqlite');
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE ouder (id INTEGER PRIMARY KEY)');
        $db->exec('CREATE TABLE kind (id INTEGER PRIMARY KEY, fkOuder INTEGER REFERENCES ouder(id) ON DELETE CASCADE)');
        $r = RelatieLezer::relaties('test', 'sqlite', $db, ['ouder', 'kind']);
        $this->assertCount(1, $r);
        $this->assertSame(['ouder', 'kind', [['id', 'fkOuder']], true, false],
            [$r[0]['tabel'], $r[0]['vreemdeTabel'], $r[0]['velden'], $r[0]['cascadeVerwijderen'], $r[0]['cascadeBijwerken']]);
        $this->assertNull(RelatieLezer::relaties('test', 'mysql', $db, ['ouder']), 'ander type: niet ondersteund');
    }

    public function testBeschrijvingZonderRommel(): void
    {
        $tekst = 'If type is Change Own Data, this field refers to the control ID where the User ID is stored';
        $this->assertSame($tekst, dbsummary_remarks($tekst . "\0\xAC??\xAC?????"));
        $this->assertSame($tekst, dbsummary_remarks($tekst . '??????????????????????¬??¬???'));
        $this->assertSame('Gewone tekst?', dbsummary_remarks('Gewone tekst?'));
        $this->assertSame('', dbsummary_remarks(''));
    }

    public function testRelatiediagramToontLinksVerwijstNaarEnRechtsGebruiktDoor(): void
    {
        $relaties = [
            ['naam' => 'a', 'tabel' => 'tblOpleidingen', 'vreemdeTabel' => 'tblGroepen', 'velden' => [['ID', 'fkOpleiding']], 'afgedwongen' => true, 'cascadeBijwerken' => false, 'cascadeVerwijderen' => false],
            ['naam' => 'b', 'tabel' => 'tblGroepen', 'vreemdeTabel' => 'tblDeelname', 'velden' => [['ID', 'fkGroep']], 'afgedwongen' => false, 'cascadeBijwerken' => false, 'cascadeVerwijderen' => false],
            ['naam' => 'c', 'tabel' => 'tblGroepen', 'vreemdeTabel' => 'tblGroepen', 'velden' => [['ID', 'fkOuder']], 'afgedwongen' => true, 'cascadeBijwerken' => false, 'cascadeVerwijderen' => false],
        ];
        $svg = dbsummary_relatiediagram($relaties, 'tblGroepen');
        $this->assertTrue(str_contains($svg, '<svg'));
        $this->assertTrue(str_contains($svg, 'href="#db-tabel-tblopleidingen"'));
        $this->assertTrue(str_contains($svg, 'href="#db-tabel-tbldeelname"'));
        $this->assertTrue(str_contains($svg, 'db-dg-los'), 'niet-afgedwongen relatie is gestippeld');
        $this->assertTrue(str_contains($svg, 'Verwijst ook naar zichzelf: fkOuder → ID'));
        $this->assertSame('', dbsummary_relatiediagram($relaties, 'tblLosseTabel'));
        $this->assertSame('', dbsummary_relatiediagram(null, 'tblGroepen'));
    }
}
