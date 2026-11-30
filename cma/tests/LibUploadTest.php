<?php

declare(strict_types=1);

/**
 * LibUploadTest — App\Library\LibUpload (de vervanger van de ASP-klasse libUpload): wat Save() doet met $_FILES, de bestandsnaam (origineel,
 * Random, vooraf ingesteld, opgeschoond), het pad, de grensregel van Upload::sizeError(), en de VBScript-achtige toegang (objUpload("veld"),
 * $obj->filename()). move_uploaded_file() werkt alleen voor een echte HTTP-upload; de test gebruikt een subklasse die de move-stap vervangt
 * (LibUpload::moveUploadedFile()), de rest is de echte code.
 *
 * Run with: php cma/tests/TestRunner.php LibUploadTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\LibUpload;
use App\Library\Settings;

/** LibUpload met een move-stap die in de CLI werkt. */
class TestLibUpload extends LibUpload
{
    public bool $moveSlaagt = true;

    protected function moveUploadedFile(string $from, string $to): bool
    {
        return $this->moveSlaagt && @rename($from, $to);
    }
}

class LibUploadTest extends TestCase
{
    private string $root = '';
    /** @var array<string,mixed> */
    private array $bewaard = [];

    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_lu_' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->bewaard = ['files' => $_FILES, 'post' => $_POST, 'server' => $_SERVER, 'env' => $_ENV['UPLOAD_MAX_MB'] ?? null];
        $_FILES = [];
        $_POST = [];
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        unset($_ENV['UPLOAD_MAX_MB']);
        Settings::reset();
    }

    public function tearDown(): void
    {
        $_FILES = $this->bewaard['files'];
        $_POST = $this->bewaard['post'];
        $_SERVER = $this->bewaard['server'];
        $this->bewaard['env'] === null ? $this->unsetEnv() : $_ENV['UPLOAD_MAX_MB'] = $this->bewaard['env'];
        Settings::reset();
        $this->verwijder($this->root);
    }

    private function unsetEnv(): void
    {
        unset($_ENV['UPLOAD_MAX_MB']);
    }

    private function verwijder(string $pad): void
    {
        if (is_dir($pad)) {
            foreach (scandir($pad) ?: [] as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->verwijder($pad . DIRECTORY_SEPARATOR . $f);
                }
            }
            @rmdir($pad);
        } elseif (is_file($pad)) {
            @unlink($pad);
        }
    }

    /** Zet een nagemaakte upload klaar; geeft het tijdelijke pad terug. */
    private function upload(string $veld, string $naam, string $inhoud = 'inhoud', int $error = UPLOAD_ERR_OK, ?int $size = null): string
    {
        $tmp = $this->root . DIRECTORY_SEPARATOR . 'tmp_' . bin2hex(random_bytes(3));
        file_put_contents($tmp, $inhoud);
        $_FILES[$veld] = ['name' => $naam, 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => $error, 'size' => $size ?? strlen($inhoud)];
        return $tmp;
    }

    private function lu(string $pad = '/uploads', string $veld = 'file'): TestLibUpload
    {
        $u = new TestLibUpload();
        $u->Path = $pad;
        $u->Fieldname = $veld;
        return $u;
    }

    // ---------------------------------------------------------------- Save: voorwaarden

    public function testZonderUploadOfMetEenFoutcodeIsHetFalse(): void
    {
        $this->assertFalse($this->lu()->Save(), 'geen $_FILES-veld');
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $code) {
            $this->upload('file', 'a.txt', 'x', $code);
            $this->assertFalse($this->lu()->Save(), 'foutcode ' . $code);
        }
        $this->assertSame([], glob($this->root . '/uploads/*') ?: [], 'bij een fout wordt er niets geschreven');
        $_FILES['file'] = ['name' => ['a', 'b'], 'tmp_name' => ['x', 'y'], 'error' => [0, 0], 'size' => [1, 1]];
        $this->assertFalse($this->lu()->Save(), 'een meervoudig veld (array van fouten) wordt niet als geslaagd gezien');
    }

    public function testEenAnderVeldnaamWordtGebruikt(): void
    {
        $this->upload('bijlage', 'x.txt');
        $this->assertFalse($this->lu('/u', 'file')->Save());
        $this->assertTrue($this->lu('/u', 'bijlage')->Save());
    }

    public function testEenTeGrootBestandWordtGeweigerdMetDeMeldingEnHetFormSizeSignaal(): void
    {
        $_ENV['UPLOAD_MAX_MB'] = '1';
        Settings::reset();
        $this->upload('file', 'groot.bin', 'x', UPLOAD_ERR_OK, 2 * 1024 * 1024);
        $u = $this->lu();
        $this->assertFalse($u->Save());
        $this->assertStringContainsString('Bestand te groot (2 MB, maximaal 1 MB)', $u->LastError);
        $this->assertSame(UPLOAD_ERR_FORM_SIZE, $_FILES['file']['error'], 'de aanroeper ziet het als FORM_SIZE en kent die melding');
        $this->assertFalse(is_file($this->root . '/uploads/groot.bin'));
        $this->upload('file', 'net-goed.bin', 'x', UPLOAD_ERR_OK, 1024 * 1024);
        $this->assertTrue($this->lu()->Save(), 'precies op de grens mag');
    }

    // ---------------------------------------------------------------- Save: naam en pad

    public function testEenGewoneUploadKomtOnderDeOrigineleNaamTerecht(): void
    {
        $this->upload('file', 'verslag.pdf', 'PDF-inhoud');
        $u = $this->lu('/uploads/2026');
        $this->assertTrue($u->Save());
        $this->assertSame('verslag.pdf', $u->Filename);
        $this->assertSame('/uploads/2026/', $u->FullLocalPath);
        $this->assertSame('PDF-inhoud', file_get_contents($this->root . '/uploads/2026/verslag.pdf'));
        $this->assertSame(['filename' => 'verslag.pdf', 'path' => '/uploads/2026', 'fullPath' => '/uploads/2026/verslag.pdf', 'random' => false], $u->getFileInfo());
    }

    public function testHetPadWordtGenormaliseerdEnDeMapWordtAangemaakt(): void
    {
        foreach (['uploads/a/b', '/uploads/a/b/', '/uploads/a/b\\', 'uploads/a/b///'] as $i => $pad) {
            $this->upload('file', 'f' . $i . '.txt');
            $u = $this->lu($pad);
            $this->assertTrue($u->Save(), $pad);
            $this->assertSame('/uploads/a/b/', $u->FullLocalPath, $pad);
            $this->assertTrue(is_file($this->root . '/uploads/a/b/f' . $i . '.txt'), $pad);
        }
        $this->upload('file', 'root.txt');
        $u = $this->lu('');
        $this->assertTrue($u->Save());
        $this->assertSame('/', $u->FullLocalPath, 'zonder pad: de documentroot zelf');
        $this->assertTrue(is_file($this->root . '/root.txt'));
    }

    public function testDubbelePuntenInDeNaamWordenEnkelePunten(): void
    {
        foreach (['def..docx' => 'def.docx', 'a...b.txt' => 'a.b.txt', 'x....y' => 'x.y', 'gewoon.v1.2.txt' => 'gewoon.v1.2.txt'] as $in => $uit) {
            $this->upload('file', $in);
            $u = $this->lu();
            $this->assertTrue($u->Save());
            $this->assertSame($uit, $u->Filename, $in);
        }
    }

    public function testEenOpgegevenPadInDeBestandsnaamWordtAfgekapt(): void
    {
        foreach (['../../evil.txt' => 'evil.txt', 'map/sub/doc.txt' => 'doc.txt', '/abs/lijn.txt' => 'lijn.txt'] as $in => $uit) {
            $this->upload('file', $in);
            $u = $this->lu('/uploads');
            $this->assertTrue($u->Save());
            $this->assertSame($uit, $u->Filename, $in);
            $this->assertTrue(is_file($this->root . '/uploads/' . $uit), $in);
        }
        $this->assertFalse(is_file($this->root . '/evil.txt'), 'niets buiten het uploadpad');
        $this->assertFalse(is_file(dirname($this->root) . '/evil.txt'));
    }

    public function testEenBackslashPadMetDubbelePuntenKanDeMapNietUit(): void
    {
        // op Linux is een backslash geen scheidingsteken voor basename(); de regel voor dubbele punten maakt van "..\..\x" iets dat niet naar boven kan
        $this->upload('file', '..\\..\\evil.txt');
        $u = $this->lu('/uploads');
        $u->Save();
        $this->assertFalse(strpos($u->Filename, '..') !== false, 'geen ".." in de naam: ' . $u->Filename);
        $this->assertFalse(is_file(dirname($this->root) . '/evil.txt'));
    }

    public function testRandomGeeftEenUniekeNaamMetDeExtensie(): void
    {
        $namen = [];
        for ($i = 0; $i < 3; $i++) {
            $this->upload('file', 'Origineel.JPG');
            $u = $this->lu();
            $u->Random = true;
            $this->assertTrue($u->Save());
            $this->assertTrue(preg_match('/^upload_[0-9a-f]+\.[0-9]+\.JPG$/', $u->Filename) === 1, $u->Filename);
            $namen[] = $u->Filename;
        }
        $this->assertSame(3, count(array_unique($namen)), 'elke keer een andere naam');
        $this->upload('file', 'zonder-extensie');
        $u = $this->lu();
        $u->Random = true;
        $u->Save();
        $this->assertTrue(substr($u->Filename, -1) === '.', 'zonder extensie eindigt de naam op een punt: ' . $u->Filename);
    }

    public function testEenVoorafIngesteldeNaamBlijftStaanMaarRandomWintErVan(): void
    {
        $this->upload('file', 'upload.txt');
        $u = $this->lu();
        $u->Filename = 'vervang.txt';
        $this->assertTrue($u->Save());
        $this->assertSame('vervang.txt', $u->Filename, 'het vervang-bestand-scenario kiest zelf de naam');
        $this->assertTrue(is_file($this->root . '/uploads/vervang.txt'));

        $this->upload('file', 'upload.txt');
        $u = $this->lu();
        $u->Filename = 'vervang.txt';
        $u->Random = true;
        $u->Save();
        $this->assertTrue($u->Filename !== 'vervang.txt', 'Random overschrijft de vooraf ingestelde naam');
    }

    public function testEenBestaandBestandMetDezelfdeNaamWordtStilzwijgendOverschreven(): void
    {
        // karakterisatie: er is geen botsingscontrole; wie dat nodig heeft gebruikt Random of controleert zelf
        $this->upload('file', 'dubbel.txt', 'eerste');
        $this->assertTrue($this->lu()->Save());
        $this->upload('file', 'dubbel.txt', 'tweede');
        $this->assertTrue($this->lu()->Save());
        $this->assertSame('tweede', file_get_contents($this->root . '/uploads/dubbel.txt'));
        $this->assertSame(1, count(glob($this->root . '/uploads/dubbel*') ?: []));
    }

    public function testUitvoerbareBestandstypenWordenAltijdGeweigerd(): void
    {
        foreach (['shell.php', 'a.phtml', 'x.PHP', 'x.asp', 'x.aspx', 'web.config', 'run.exe', 'x.php.', 'x.php ', 'x.jpg.php', 'x.asp;.jpg', 'script.ps1'] as $naam) {
            $this->upload('file', $naam, 'inhoud');
            $u = $this->lu();
            $this->assertFalse($u->Save(), "$naam moet geweigerd worden");
            $this->assertStringContainsString('niet toegestaan', (string) $u->LastError, $naam);
            $this->assertFalse(is_file($this->root . '/uploads/' . $naam), "$naam is niet opgeslagen");
        }
    }

    public function testGewoneBestandenEnDubbeleExtensiesMetEenVeiligeLaatsteMogenWel(): void
    {
        foreach (['foto.jpg', 'rapport.pdf', 'x.php.jpg', 'notities.txt', 'data.csv'] as $naam) {
            $this->upload('file', $naam, 'inhoud');
            $this->assertTrue($this->lu()->Save(), "$naam moet kunnen");
        }
    }

    public function testEenVoorafIngesteldeNaamKrijgtNooitEenPad(): void
    {
        mkdir($this->root . '/ander', 0777, true);
        $this->upload('file', 'x.txt', 'inhoud');
        $u = $this->lu('/uploads');
        $u->Filename = '../ander/buiten.txt';
        $this->assertTrue($u->Save());
        $this->assertFalse(is_file($this->root . '/ander/buiten.txt'), 'niet buiten het uploadpad');
        $this->assertTrue(is_file($this->root . '/uploads/buiten.txt'), 'wel als gewone bestandsnaam in het uploadpad');
        $this->upload('file', 'x.txt', 'inhoud');
        $u = $this->lu('/uploads');
        $u->Filename = '../ander/shell.php';
        $this->assertFalse($u->Save(), 'de extensiecontrole geldt ook voor een ingestelde naam');
    }

    public function testDeInstellingBeperktTotEenLijstMaarLaatNooitEenUitvoerbaarTypeToe(): void
    {
        putenv('UPLOAD_ALLOWED_EXTENSIONS=pdf,jpg');
        \App\Library\Settings::reset();
        try {
            $this->upload('file', 'a.pdf');
            $this->assertTrue($this->lu()->Save());
            $this->upload('file', 'a.txt');
            $u = $this->lu();
            $this->assertFalse($u->Save(), 'txt staat niet in de lijst');
            $this->assertStringContainsString('toegestaan: pdf, jpg', (string) $u->LastError);
            putenv('UPLOAD_ALLOWED_EXTENSIONS=pdf,php');
            \App\Library\Settings::reset();
            $this->upload('file', 'a.php');
            $this->assertFalse($this->lu()->Save(), 'php blijft geweigerd, ook als het in de lijst staat');
        } finally {
            putenv('UPLOAD_ALLOWED_EXTENSIONS');
            \App\Library\Settings::reset();
        }
    }

    public function testEenMisluktVerplaatsenGeeftFalse(): void
    {
        $this->upload('file', 'x.txt');
        $u = $this->lu();
        $u->moveSlaagt = false;
        $this->assertFalse($u->Save());
        $this->assertTrue(is_dir($this->root . '/uploads'), 'de map is wel aangemaakt');
        $this->assertFalse(is_file($this->root . '/uploads/x.txt'));
    }

    public function testDeEchteMoveUploadedFileWeigertEenNietGeuploadBestand(): void
    {
        // zonder subklasse: move_uploaded_file() accepteert alleen echt ontvangen uploads, dus een bestand dat iemand in $_FILES schrijft
        // (bijvoorbeeld via een gemanipuleerde tmp_name naar /etc/passwd) wordt NIET verplaatst
        $tmp = $this->upload('file', 'x.txt');
        $u = new LibUpload();
        $u->Path = '/uploads';
        $this->assertFalse($u->Save());
        $this->assertTrue(is_file($tmp), 'het bronbestand is onaangeroerd');
        $this->assertFalse(is_file($this->root . '/uploads/x.txt'));
    }

    // ---------------------------------------------------------------- VBScript-achtige toegang

    public function testObjUploadLeestPostVelden(): void
    {
        $_POST = ['hid_path' => '/uploads/x', 'naam' => 'Jan'];
        $u = new LibUpload();
        $this->assertSame('/uploads/x', $u->objUpload('hid_path')->value);
        $this->assertSame('Jan', $u->objUpload('naam')->value);
        $this->assertSame('', $u->objUpload('bestaat_niet')->value, 'een ontbrekend veld: leeg, geen fout');
        $_POST['later'] = 'x';
        $this->assertSame('', $u->objUpload('later')->value, 'de velden worden bij het aanmaken gelezen');
    }

    public function testEenEigenschapAlsMethodeIsHoofdletterongevoelig(): void
    {
        $u = new LibUpload();
        $u->Filename = 'a.txt';
        $u->Path = '/p';
        $this->assertSame('a.txt', $u->Filename());
        $this->assertSame('a.txt', $u->filename());
        $this->assertSame('a.txt', $u->FILENAME());
        $this->assertSame('/p', $u->path());
        $this->assertSame(false, $u->random());
        $this->assertSame('file', $u->fieldname());
        $this->assertSame('', $u->lasterror());
    }

    public function testEenOnbekendeMethodeGooitEenUitzondering(): void
    {
        $u = new LibUpload();
        try {
            $u->bestaatNiet();
            $this->assertTrue(false, 'moet een uitzondering geven');
        } catch (\BadMethodCallException $e) {
            $this->assertStringContainsString('undefined method', $e->getMessage());
        }
    }
}
