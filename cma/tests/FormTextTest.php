<?php
/**
 * lib_FormText(): een formulier als tabel voor in een mail, met velden die overgeslagen, apart gezet of weggelaten worden.
 *
 * Run with: php tests/TestRunner.php FormTextTest
 */

require_once __DIR__ . '/TestRunner.php';

class FormTextTest extends TestCase
{
    private array $post;

    public function setUp(): void
    {
        $this->post = $_POST;
        // zoals Bootstrap: de bibliotheek wordt vanuit een functie geladen
        (static function (): void { require_once dirname(__DIR__, 2) . '/library/library.inc'; })();
        $_POST = ['required-roepnaam' => 'Zoë', 'wachtwoord1' => 'geheim', 'cursus' => 'A1', 'KOSTEN_B2' => '99', 'leeg' => ''];
    }

    public function tearDown(): void
    {
        $_POST = $this->post;
        lib_FormText_Skip('action,nextpage,unique_code,hp_value,wachtwoord,login,loginnaam');
        lib_FormText_Exclude('');
        lib_FormText_Sensitive('');
    }

    public function testZonderInstellingenStaatAllesErin(): void
    {
        $t = lib_FormText('', '');
        $this->assertStringContainsString('>Roepnaam</td>', $t);
        $this->assertStringContainsString('A1', $t);
        $this->assertStringNotContainsString('Leeg', $t);
    }

    public function testOverslaanGeldtVoorDeHeleTekst(): void
    {
        lib_FormText_Skip('KOSTEN_B2,wachtwoord1');
        lib_FormText_Sensitive('roepnaam,wachtwoord1');
        $t = lib_FormText('', '');
        $this->assertStringNotContainsString('geheim', $t);
        $this->assertStringNotContainsString('99', $t);
    }

    public function testGevoeligeVeldenStaanInDeTweedeTabel(): void
    {
        lib_FormText_Sensitive('roepnaam,wachtwoord1');
        [$eerste, $tweede] = explode('</table><br><table', lib_FormText('', ''));
        $this->assertStringContainsString('Cursus', $eerste);
        $this->assertStringNotContainsString('Roepnaam', $eerste);
        $this->assertStringContainsString('Roepnaam', $tweede);
    }

    public function testWaardeIsPreciesEenKeerGecodeerd(): void
    {
        $_POST = ['opmerking' => "Regel 1 \"citaat\" & <b>\r\nRegel 2 O'Neill €", 'naam' => 'Zo&#235;'];
        $t = lib_FormText('', '');
        $this->assertStringContainsString('Regel 1 &quot;citaat&quot; &amp; &lt;b&gt;<br>Regel 2 O&apos;Neill €', $t);
        $this->assertStringContainsString('Zoë', $t);
        $this->assertStringNotContainsString('&amp;apos;', $t);
        $this->assertStringNotContainsString('&nbsp;', $t);
    }
}
