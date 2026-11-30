<?php

declare(strict_types=1);

/**
 * ReportExporterTest — Cma\ReportExporter: de bouwstenen toCSV/toExcel/toJSON/toHTML (in dit proces) en de downloads downloadCSV/Excel/
 * JSON/HTML en exportFromBuilder (via een echte kleine webserver, zodat statuscode, koppen en body zichtbaar zijn, en de exit daarna).
 * Dekt: BOM en scheidingsteken, kolomvolgorde, ontbrekende waarden, ja/nee, aanhalingstekens/nieuwe regels/Unicode, grote sets, JSON-reparatie van
 * kapotte UTF-8, HTML-escaping, de bestandsnaam (geen koppen-injectie), uitvoer die de pagina al had, de foutteksten, en een SQLite-query.
 * Bekende beperking, vastgelegd: formule-tekens aan het begin van een cel (=, +, -, @) worden niet geneutraliseerd (CSV-injectie).
 *
 * Run with: php cma/tests/TestRunner.php ReportExporterTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/LocalHttpServer.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\ReportExporter;

class ReportExporterTest extends TestCase
{
    private const BOM = "\xEF\xBB\xBF";
    private ?LocalHttpServer $srv = null;
    /** @var string[] */
    private array $tmp = [];

    public function tearDown(): void
    {
        if ($this->srv !== null) {
            $this->srv->stop();
        }
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function rijen(): array
    {
        return [
            ['id' => 1, 'naam' => 'Alice', 'actief' => true, 'notitie' => null, 'bedrag' => 12.5],
            ['id' => 2, 'naam' => 'Bob; "de" bouwer', 'actief' => false, 'notitie' => "regel1\nregel2", 'bedrag' => 0],
        ];
    }

    // ---------------------------------------------------------------- toCSV / toExcel

    public function testCsvHeeftEenBomEnPuntkommaEnDeKoppenUitDeEersteRij(): void
    {
        $csv = ReportExporter::toCSV($this->rijen());
        $this->assertTrue(strpos($csv, self::BOM) === 0, 'BOM voor Excel');
        $lijnen = explode("\n", substr($csv, 3));
        $this->assertSame('id;naam;actief;notitie;bedrag', $lijnen[0]);
        $this->assertSame('1;Alice;Ja;;12.5', $lijnen[1], 'true is Ja, null is leeg');
        $this->assertSame('2;"Bob; ""de"" bouwer";Nee;"regel1', $lijnen[2], 'scheidingsteken, quotes en een nieuwe regel worden gequote');
        $this->assertSame('regel2";0', $lijnen[3]);
    }

    public function testEenAndereScheidingEnEnclosure(): void
    {
        $csv = ReportExporter::toCSV([['a' => 'x,y', 'b' => "z'1"]], [], ',', "'");
        $this->assertSame("a,b\n'x,y','z''1'\n", substr($csv, 3));
    }

    public function testKoppenBepalenDeVolgordeEnOntbrekendeWaardenWordenLeeg(): void
    {
        $csv = substr(ReportExporter::toCSV([['b' => 2, 'a' => 1], ['a' => 3]], ['a', 'b', 'c']), 3);
        $this->assertSame("a;b;c\n1;2;\n3;;\n", $csv, 'kolomvolgorde van de koppen, ontbrekend = leeg, onbekende kolom c = leeg');
    }

    public function testEenLegeSetGeeftAlleenDeBomOfAlleenDeKoppen(): void
    {
        $this->assertSame(self::BOM, ReportExporter::toCSV([]));
        $this->assertSame(self::BOM . "a;b\n", ReportExporter::toCSV([], ['a', 'b']));
    }

    public function testUnicodeBlijftHeel(): void
    {
        $csv = ReportExporter::toCSV([['naam' => 'Éé ü ñ € 日本']]);
        $this->assertStringContainsString('Éé ü ñ € 日本', $csv);
    }

    public function testExcelIsCsvMetPuntkomma(): void
    {
        $this->assertSame(ReportExporter::toCSV($this->rijen(), [], ';', '"'), ReportExporter::toExcel($this->rijen()));
    }

    public function testEenGrotereSetBlijftCompleet(): void
    {
        $data = [];
        for ($i = 1; $i <= 20000; $i++) {
            $data[] = ['id' => $i, 'tekst' => 'rij ' . $i];
        }
        $csv = ReportExporter::toCSV($data);
        $this->assertSame(20001, substr_count($csv, "\n"), 'koprij + 20000 rijen');
        $this->assertTrue(substr($csv, -strlen("20000;\"rij 20000\"\n")) === "20000;\"rij 20000\"\n", 'een cel met een spatie wordt gequote door fputcsv');
    }

    public function testFormuleTekensAanHetBeginVanEenTekstcelWordenGeneutraliseerd(): void
    {
        // Excel voert een cel die met = + - of @ begint uit als formule (CSV-injectie). Tekst die zo begint krijgt een apostrof; getallen niet.
        $csv = ReportExporter::toCSV([['x' => '=HYPERLINK("http://x","klik")'], ['x' => '@SUM(A1)'], ['x' => '-cmd|calc'], ['x' => "\tTab"]]);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\",\"\"klik\"\")\"", $csv);
        $this->assertStringContainsString("\n'@SUM(A1)\n", $csv);
        $this->assertStringContainsString("\n'-cmd|calc\n", $csv);
    }

    public function testGetallenEnGewoneTekstBlijvenZoalsZe(): void
    {
        $csv = ReportExporter::toCSV([['x' => '-5'], ['x' => '+31612345678'], ['x' => '1,5'], ['x' => -3], ['x' => 'gewoon'], ['x' => '']]);
        foreach (["\n-5\n", "\n+31612345678\n", "\n1,5\n", "\n-3\n", "\ngewoon\n"] as $verwacht) {
            $this->assertStringContainsString($verwacht, $csv);
        }
        $this->assertStringNotContainsString("'", $csv, 'geen apostrof bij getallen of gewone tekst');
    }

    public function testDeKoprijEnExcelKrijgenDezelfdeBehandeling(): void
    {
        $csv = ReportExporter::toCSV([['=A1' => 'x']]);
        $this->assertStringContainsString("'=A1", $csv, 'ook een kolomnaam');
        $this->assertStringContainsString("'=1+1", ReportExporter::toExcel([['k' => '=1+1']]));
        $this->assertSame("'=1+1", ReportExporter::neutralizeFormula('=1+1'));
        $this->assertSame(5, ReportExporter::neutralizeFormula(5), 'een geheel getal blijft een getal');
    }

    // ---------------------------------------------------------------- toJSON

    public function testJsonHeeftMetaEnData(): void
    {
        $j = json_decode(ReportExporter::toJSON($this->rijen()), true);
        $this->assertSame(2, $j['meta']['rowCount']);
        $this->assertSame(['id', 'naam', 'actief', 'notitie', 'bedrag'], $j['meta']['columns']);
        $this->assertSame(true, $j['data'][0]['actief'], 'JSON houdt echte waarden (geen Ja/Nee)');
        $this->assertSame(null, $j['data'][0]['notitie']);
        $this->assertTrue(preg_match('/^\d{4}-\d\d-\d\dT/', $j['meta']['generated']) === 1);
        $j = json_decode(ReportExporter::toJSON($this->rijen(), ['x', 'y']), true);
        $this->assertSame(['x', 'y'], $j['meta']['columns'], 'opgegeven koppen gaan in de meta');
    }

    public function testJsonPrettyEnCompactEnUnicodeEnSlashes(): void
    {
        $data = [['p' => 'a/b', 'n' => 'Éé']];
        $mooi = ReportExporter::toJSON($data, [], true);
        $kaal = ReportExporter::toJSON($data, [], false);
        $this->assertStringContainsString("\n", $mooi);
        $this->assertStringNotContainsString("\n", $kaal);
        $this->assertStringContainsString('"a/b"', $kaal, 'slashes niet geescaped');
        $this->assertStringContainsString('Éé', $kaal, 'Unicode niet geescaped');
    }

    public function testJsonRepareertKapotteUtf8EnNulBytesEnBijzondereWaarden(): void
    {
        $f = fopen('php://memory', 'r');
        $naam = new class { public function __toString(): string { return 'als-tekst'; } };
        $leeg = new \stdClass();
        $j = json_decode(ReportExporter::toJSON([['kapot' => "ab\xC3\x28cd", 'nul' => "a\0b", 'res' => $f, 'obj' => $naam, 'leeg' => $leeg, 'datum' => new \DateTimeImmutable('2026-01-02')]]), true);
        fclose($f);
        $rij = $j['data'][0];
        $this->assertTrue(is_string($rij['kapot']) && json_encode($rij['kapot']) !== false, 'ongeldige UTF-8 is hersteld, het geheel blijft geldige JSON');
        $this->assertSame('ab', substr($rij['kapot'], 0, 2));
        $this->assertSame('ab', $rij['nul'], 'nul-bytes zijn weg');
        $this->assertSame('[resource]', $rij['res']);
        $this->assertSame('als-tekst', $rij['obj']);
        $this->assertSame('[object]', $rij['leeg'] ?? '[object]');
        $this->assertTrue(!isset($j['meta']['error']));
    }

    public function testEenOnmogelijkeWaardeGeeftEenFoutDocumentEnGeenFatal(): void
    {
        $j = json_decode(ReportExporter::toJSON([['x' => NAN], ['x' => INF]]), true);
        $this->assertStringContainsString('JSON encoding failed', $j['meta']['error']);
        $this->assertSame([], $j['data']);
    }

    // ---------------------------------------------------------------- toHTML

    public function testHtmlEscaptTitelKoppenEnCellen(): void
    {
        $html = ReportExporter::toHTML([['<b>kop</b>' => '<script>alert("x")</script> & co', 'a' => "'q'"]], [], '<i>Titel</i>');
        $this->assertStringContainsString('<title>&lt;i&gt;Titel&lt;/i&gt;</title>', $html);
        $this->assertStringContainsString('<h1>&lt;i&gt;Titel&lt;/i&gt;</h1>', $html);
        $this->assertStringContainsString('<th>&lt;b&gt;kop&lt;/b&gt;</th>', $html);
        $this->assertStringContainsString('<td>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; co</td>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testHtmlStandaardtitelBooleansEnAantalRijen(): void
    {
        $html = ReportExporter::toHTML($this->rijen());
        $this->assertStringContainsString('<title>Rapport</title>', $html);
        $this->assertStringNotContainsString('<h1>', $html, 'zonder titel geen kop');
        $this->assertStringContainsString('2 rij(en)', $html);
        $this->assertStringContainsString('<td>Ja</td>', $html);
        $this->assertStringContainsString('<td>Nee</td>', $html);
        $this->assertStringContainsString('<td></td>', $html, 'null is een lege cel');
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertTrue(substr($html, -strlen("</body>\n</html>")) === "</body>\n</html>");
    }

    public function testHtmlMetNumeriekeKolomnamenGeeftGeenTypeError(): void
    {
        // kolomnamen kunnen getallen zijn (SELECT 1, 2): array_keys geeft dan ints en htmlspecialchars() onder strict_types gooide een TypeError
        $html = ReportExporter::toHTML([[1 => 'een', 2 => 'twee']]);
        $this->assertStringContainsString('<th>1</th><th>2</th>', $html);
        $this->assertStringContainsString('<td>een</td><td>twee</td>', $html);
    }

    public function testHtmlZonderGegevens(): void
    {
        $html = ReportExporter::toHTML([], ['a', 'b'], 'Leeg');
        $this->assertStringContainsString('0 rij(en)', $html);
        $this->assertStringContainsString('<th>a</th><th>b</th>', $html);
        $this->assertStringNotContainsString('<td>', $html);
    }

    public function testDeBeschikbareFormaten(): void
    {
        $f = ReportExporter::getAvailableFormats();
        $this->assertSame(['csv', 'excel', 'json', 'html', 'pdf'], array_column($f, 'value'));
        $this->assertSame([true, true, true, true, false], array_column($f, 'available'));
        $this->assertSame(['csv', 'xls', 'json', 'doc', 'pdf'], array_column($f, 'extension'));
        $this->assertTrue(isset($f[4]['disabledReason']));
    }

    // ---------------------------------------------------------------- downloads via een echte server

    /** @param array<string,mixed> $opdracht @return array{status:int,headers:array<string,string>,body:string} */
    private function download(array $opdracht): array
    {
        $this->srv ??= LocalHttpServer::start(__DIR__ . '/fixtures/export_router.php');
        $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
        $body = (string) @file_get_contents($this->srv->url('/?a=' . rawurlencode(base64_encode((string) json_encode($opdracht)))), false, $ctx);
        $headers = [];
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
                $status = (int) $m[1];
            } elseif (strpos($h, ':') !== false) {
                [$k, $v] = explode(':', $h, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    public function testDownloadCsvZetDeKoppenEnLevertAlleenHetBestand(): void
    {
        $r = $this->download(['fn' => 'downloadCSV', 'data' => $this->rijen(), 'filename' => 'mijn rapport']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('text/csv; charset=utf-8', $r['headers']['content-type']);
        $this->assertSame('attachment; filename="mijn_rapport.csv"', $r['headers']['content-disposition']);
        $this->assertSame((string) strlen($r['body']), $r['headers']['content-length'], 'Content-Length klopt met de body');
        $this->assertSame(ReportExporter::toCSV($this->rijen()), $r['body']);
        $this->assertStringNotContainsString('NA-DE-DOWNLOAD', $r['body'], 'de download eindigt met exit');
    }

    public function testDeAndereDownloadsHebbenHunEigenTypeEnExtensie(): void
    {
        $verwacht = [
            'downloadExcel' => ['application/vnd.ms-excel; charset=utf-8', 'rapport.xls'],
            'downloadJSON' => ['application/json; charset=utf-8', 'rapport.json'],
            'downloadHTML' => ['application/msword; charset=utf-8', 'rapport.doc'],
        ];
        foreach ($verwacht as $fn => [$type, $naam]) {
            $r = $this->download(['fn' => $fn, 'data' => $this->rijen(), 'title' => 'T']);
            $this->assertSame($type, $r['headers']['content-type'], $fn);
            $this->assertSame('attachment; filename="' . $naam . '"', $r['headers']['content-disposition'], $fn);
            $this->assertSame((string) strlen($r['body']), $r['headers']['content-length'], $fn);
            $this->assertStringNotContainsString('NA-DE-DOWNLOAD', $r['body'], $fn);
        }
        $this->assertStringContainsString('<h1>T</h1>', $this->download(['fn' => 'downloadHTML', 'data' => $this->rijen(), 'title' => 'T'])['body']);
        $this->assertSame(2, json_decode($this->download(['fn' => 'downloadJSON', 'data' => $this->rijen()])['body'], true)['meta']['rowCount']);
    }

    public function testDeBestandsnaamIsOpgeschoondEnKanGeenKoppenInjecteren(): void
    {
        $gevallen = [
            'a/b\\c:d*e?"<>|' => 'abcde',
            "x\r\nSet-Cookie: a=b" => 'xSet-Cookie_ab',
            '../../etc/passwd' => '....etcpasswd',
            'Verslag 2026-11 (def).v2' => 'Verslag_2026-11_def.v2',
            'Éé ü' => '_',
            '' => 'rapport',
            '///' => 'rapport',
            str_repeat('a', 150) => str_repeat('a', 100),
        ];
        foreach ($gevallen as $in => $uit) {
            $r = $this->download(['fn' => 'downloadCSV', 'data' => [['a' => 1]], 'filename' => (string) $in]);
            $this->assertSame('attachment; filename="' . $uit . '.csv"', $r['headers']['content-disposition'], var_export($in, true));
            $this->assertFalse(isset($r['headers']['set-cookie']), 'geen geinjecteerde kop');
        }
    }

    public function testEenExportVanEenKolomEnEenKorteRijWordtNietGeweigerd(): void
    {
        // BOM + "a\n1\n" is 7 bytes; de controle weigerde alles onder 10 bytes als "geen gegevens"
        $r = $this->download(['fn' => 'downloadCSV', 'data' => [['a' => 1]]]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(self::BOM . "a\n1\n", $r['body']);
        $this->assertSame('attachment; filename="rapport.csv"', $r['headers']['content-disposition']);
    }

    public function testEenBestandZonderInhoudWordtGeweigerdMetEenTekst(): void
    {
        $r = $this->download(['fn' => 'downloadCSV', 'data' => []]);
        $this->assertSame('text/plain; charset=utf-8', $r['headers']['content-type']);
        $this->assertStringContainsString('bestand bevat geen gegevens', $r['body']);
        $this->assertFalse(isset($r['headers']['content-disposition']), 'geen download van een leeg bestand');
    }

    public function testEenNaamDieEenNulIsWordtRapport(): void
    {
        // karakterisatie: empty('0') is waar, dus de naam "0" wordt "rapport"
        $r = $this->download(['fn' => 'downloadCSV', 'data' => [['a' => 1]], 'filename' => '0']);
        $this->assertSame('attachment; filename="rapport.csv"', $r['headers']['content-disposition']);
    }

    public function testUitvoerDieDePaginaAlHadKomtNietInHetBestand(): void
    {
        $r = $this->download(['fn' => 'downloadCSV', 'data' => [['a' => 1]], 'pending' => true]);
        $this->assertStringNotContainsString('SCHIL-UITVOER', $r['body']);
        $this->assertStringNotContainsString('NOG-EEN-BUFFER', $r['body']);
        $this->assertSame(ReportExporter::toCSV([['a' => 1]]), $r['body']);
        $this->assertSame('attachment; filename="rapport.csv"', $r['headers']['content-disposition'], 'de koppen zijn nog te zetten: er was niets verstuurd');
    }

    // ---------------------------------------------------------------- exportFromBuilder (SQLite)

    private function db(): string
    {
        $pad = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_exp_' . bin2hex(random_bytes(4)) . '.sqlite';
        $pdo = new \PDO('sqlite:' . $pad);
        $pdo->exec("CREATE TABLE tblKlant (ID INTEGER, Naam TEXT, Plaats TEXT); INSERT INTO tblKlant VALUES (1,'Alice','Utrecht'),(2,'Bob',NULL)");
        $pdo = null;
        $this->tmp[] = $pad;
        return $pad;
    }

    public function testExportFromBuilderInElkFormaat(): void
    {
        $db = $this->db();
        $q = ['fn' => 'exportFromBuilder', 'db' => $db, 'sql' => 'SELECT ID, Naam, Plaats FROM tblKlant ORDER BY ID', 'filename' => 'klanten', 'title' => 'Klanten'];
        $csv = $this->download($q + ['format' => 'csv']);
        $this->assertSame('attachment; filename="klanten.csv"', $csv['headers']['content-disposition']);
        $this->assertSame(self::BOM . "ID;Naam;Plaats\n1;Alice;Utrecht\n2;Bob;\n", $csv['body']);
        $this->assertSame($csv['body'], $this->download($q + ['format' => 'onbekend'])['body'], 'een onbekend formaat is CSV');
        $this->assertSame($csv['body'], $this->download($q + ['format' => 'excel'])['body']);
        $this->assertSame('attachment; filename="klanten.xls"', $this->download($q + ['format' => 'excel'])['headers']['content-disposition']);
        $json = json_decode($this->download($q + ['format' => 'json'])['body'], true);
        $this->assertSame(['ID', 'Naam', 'Plaats'], $json['meta']['columns']);
        $this->assertSame('Alice', $json['data'][0]['Naam']);
        $html = $this->download($q + ['format' => 'html']);
        $this->assertStringContainsString('<h1>Klanten</h1>', $html['body']);
        $this->assertSame('attachment; filename="klanten.doc"', $html['headers']['content-disposition']);
    }

    public function testExportFromBuilderMeldtFoutenAlsTekst(): void
    {
        $db = $this->db();
        $leeg = $this->download(['fn' => 'exportFromBuilder', 'db' => $db, 'sql' => 'SELECT ID FROM tblKlant WHERE ID > 99', 'format' => 'csv']);
        $this->assertSame('text/plain; charset=utf-8', $leeg['headers']['content-type']);
        $this->assertSame('Geen gegevens gevonden om te exporteren', $leeg['body']);
        $this->assertFalse(isset($leeg['headers']['content-disposition']), 'geen download bij een leeg resultaat');

        $pdf = $this->download(['fn' => 'exportFromBuilder', 'db' => $db, 'sql' => 'SELECT ID FROM tblKlant', 'format' => 'pdf']);
        $this->assertSame('PDF export is nog niet beschikbaar', $pdf['body']);

        $fout = $this->download(['fn' => 'exportFromBuilder', 'db' => $db, 'sql' => 'DELETE FROM tblKlant', 'format' => 'csv']);
        $this->assertStringContainsString('Fout bij uitvoeren query:', $fout['body'], 'alleen een SELECT mag geexporteerd worden');
        $this->assertSame('text/plain; charset=utf-8', $fout['headers']['content-type']);
        $this->assertSame(2, (int) (new \PDO('sqlite:' . $db))->query('SELECT COUNT(*) FROM tblKlant')->fetchColumn(), 'er is niets verwijderd');
    }
}
