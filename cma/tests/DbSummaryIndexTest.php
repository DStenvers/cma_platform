<?php
/**
 * Database-structuurtool: velden vooraan in een index staan met een * in de kolomlijst, onder de tabel staat een lijst met de indexen en
 * de beschrijving van een kolom toont geen buffer-rommel meer.
 *
 * Run with: php cma/tests/TestRunner.php DbSummaryIndexTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/tools/dbsummary_helpers.php';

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
        $this->assertTrue(str_contains($html, '<td>login</td><td><span class="db-kop-ster">*</span> userLogin, userPassword</td>'));
        $this->assertTrue(str_contains($html, 'primaire sleutel'));
        $this->assertTrue(str_contains(dbsummary_indexlijst([]), 'Geen indexen'));
        $this->assertTrue(str_contains(dbsummary_indexlijst(null), 'niet te lezen'));
    }

    public function testBeschrijvingZonderRommel(): void
    {
        $tekst = 'If type is Change Own Data, this field refers to the control ID where the User ID is stored';
        $this->assertSame($tekst, dbsummary_remarks($tekst . "\0\xAC??\xAC?????"));
        $this->assertSame($tekst, dbsummary_remarks($tekst . '??????????????????????¬??¬???'));
        $this->assertSame('Gewone tekst?', dbsummary_remarks('Gewone tekst?'));
        $this->assertSame('', dbsummary_remarks(''));
    }
}
