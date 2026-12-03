<?php
/**
 * Setting db_unicode_codes: characters outside Windows-1252 (Turkish ı and ş) are stored in Access
 * as &#NNN; instead of '?', and come back as the character on read. Off by default.
 */
require_once __DIR__ . '/TestRunner.php';

use App\Library\Database;

class DatabaseUnicodeCodesTest extends TestCase
{
    private function metCodes(callable $f)
    {
        Database::setUnicodeCodes(true);
        try {
            return $f();
        } finally {
            Database::setUnicodeCodes(null);
        }
    }

    public function testOffKeepsQuestionMarkAndLeavesCodesAlone(): void
    {
        Database::setUnicodeCodes(false);
        $this->assertSame("x='T?k'", Database::encodeForOdbc("x='Tık'"));
        $this->assertSame('T&#305;k', Database::fromOdbc('T&#305;k'));
        Database::setUnicodeCodes(null);
    }

    public function testOnlyCharactersOutsideWindows1252BecomeACode(): void
    {
        $out = $this->metCodes(fn() => Database::encodeForOdbc("x='Gökçen Tıkız Büşra € – ’'"));
        $this->assertSame("x='G\xF6k\xE7en T&#305;k&#305;z B\xFC&#351;ra \x80 \x96 \x92'", $out);
    }

    public function testRoundTrip(): void
    {
        $text = "Gökçen Tıkız, Büşra Çağ → 😀 € é";
        $terug = $this->metCodes(fn() => Database::fromOdbc(Database::encodeForOdbc($text)));
        $this->assertSame($text, $terug);
    }

    public function testExistingHtmlEntitiesStayAsTheyAre(): void
    {
        $html = '&#39; &#233; &#8364; &amp; &#xE9; &#55296; &#99999999;';
        $this->assertSame($html, $this->metCodes(fn() => Database::fromOdbc($html)));
    }

    public function testWindows1252BytesAndCodesInOneValue(): void
    {
        $this->assertSame('Gökçen Tıkız', $this->metCodes(fn() => Database::fromOdbc("G\xF6k\xE7en T&#305;k&#305;z")));
    }
}
