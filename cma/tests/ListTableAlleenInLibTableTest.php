<?php
/**
 * ListTableAlleenInLibTableTest — een lijst in de CMA is altijd een <lib-table>: elke <table class="listtable ..."> in de broncode staat
 * direct in een <lib-table>. Zo blijft filteren, sorteren, exporteren en de vaste kop overal hetzelfde, en komt er geen losse tabel bij.
 *
 * Uitzondering (met reden): reportdetails.php, de gegroepeerde variant ($strGroupField1 != ''): die heeft rijen met geneste tabellen
 * waar lib-table niet mee overweg kan.
 *
 * Run with: php cma/tests/TestRunner.php ListTableAlleenInLibTableTest
 */

require_once __DIR__ . '/TestRunner.php';

class ListTableAlleenInLibTableTest extends TestCase
{
    private const UITZONDERING = 'reportdetails.php';

    /** @return string[] */
    private function bronbestanden(): array
    {
        return array_values(array_filter($this->platformBestanden(['cma'], 'php|js', ['tests', 'cypress', 'node_modules', 'vendor', 'migrations', 'ckeditor']),
            static fn(string $pad): bool => !str_ends_with($pad, '.min.js')));
    }

    public function testElkeListtableStaatInEenLibTable(): void
    {
        $fout = [];
        foreach ($this->bronbestanden() as $pad) {
            if (basename($pad) === self::UITZONDERING || basename($pad) === 'documentation.php') {
                continue;
            }
            $tekst = (string) file_get_contents($pad);
            if (!preg_match_all('/<table\b[^>]*class="[^"]*\blisttable\b/i', $tekst, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as [$_, $pos]) {
                // Ver genoeg terug voor een <lib-table> met zijn attributen over meer regels (logreader.php)
                $voor = substr($tekst, max(0, $pos - 600), min(600, $pos));
                // Witruimte ertussen mag, ook \r\n: in een site haalt composer het platform op Windows met CRLF binnen. In het label mag
                // een PHP-echo staan (in export-filename van de 404-tabel), met een groter-dan-teken erin.
                if (!preg_match('/<lib-table\b(?:<\?.*?\?>|[^<>])*>\s*$/is', $voor)) {
                    $fout[] = basename($pad) . ' (regel ' . (substr_count(substr($tekst, 0, $pos), "\n") + 1) . ')';
                }
            }
        }
        $this->assertSame([], $fout, 'een <table class="listtable"> zonder <lib-table> eromheen: ' . implode(', ', $fout));
    }

    public function testDeQueryPreviewGebruiktLibTable(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/webcomponents/cma-query-preview.js');
        $this->assertStringContainsString("'<lib-table><table class=\"listtable", $js);
        $this->assertStringContainsString("</tbody></table></lib-table>", $js);
    }
}
