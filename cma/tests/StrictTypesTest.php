<?php
/**
 * StrictTypesTest — bestanden in de omgezette mappen hebben declare(strict_types=1) als eerste statement (zodat het niet teruglopen), en de
 * gevallen die bij het omzetten opvielen werken nog zoals vóór de omzetting.
 *
 * Strict types geldt voor aanroepen VANUIT het bestand met de declaratie. Een helper die een niet-strikte aanroeper een int of null laat doorgeven
 * aan een interne functie, krijgt dan een TypeError. Zie scripts/strict_types_fuzz.php voor het harnas dat zulke gevallen vindt.
 *
 * Run with: php cma/tests/TestRunner.php StrictTypesTest
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Arr;
use App\Library\SQL;

class StrictTypesTest extends TestCase
{
    /** Mappen/bestanden die strikt zijn (patronen relatief aan de repo-root). Een nieuwe omgezette map komt hier bij. */
    private const STRICT = [
        'cma/classes/Sql/*.php',
        'cma/classes/SqlProcessor.php',
        'cma/classes/SqlParser.php',
        'cma/classes/QueryBuilder.php',
        'src/helpers/SQL.php',
        'src/helpers/SqlTranslator.php',
        'src/helpers/DatabaseRelease.php',
        'src/helpers/Settings.php',
        'src/helpers/Str.php',
        'src/helpers/Arr.php',
        'src/helpers/ColumnMajorArray.php',
        'src/helpers/DatabaseException.php',
        'src/helpers/Date.php',
        'src/helpers/Encryption.php',
        'src/helpers/EnvFile.php',
        'src/helpers/FormControls.php',
        'src/helpers/Hilight.php',
        'src/helpers/Html.php',
        'src/helpers/JsonSchema.php',
        'src/helpers/RecordSet.php',
        'src/helpers/Regexp.php',
        'src/helpers/Request.php',
        'src/helpers/Server.php',
        'src/helpers/Table.php',
        'src/helpers/Upload.php',
    ];

    /** Bewust niet strikt, met reden. */
    private const UITZONDERINGEN = [];

    public function testElkBestandInDeOmgezetteMappenIsStrikt(): void
    {
        $root = dirname(__DIR__, 2);
        $zonder = [];
        $aantal = 0;
        foreach (self::STRICT as $patroon) {
            foreach (glob($root . '/' . $patroon) ?: [] as $f) {
                $rel = substr($f, strlen($root) + 1);
                if (isset(self::UITZONDERINGEN[$rel])) {
                    continue;
                }
                $aantal++;
                $src = (string) file_get_contents($f);
                // het eerste statement na <?php (kopcommentaar mag ervoor)
                $ok = false;
                foreach (token_get_all($src) as $i => $t) {
                    if ($i === 0 || (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                        continue;
                    }
                    $ok = is_array($t) && $t[0] === T_DECLARE && preg_match('/^<\?php\s.*?declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/s', $src) === 1;
                    break;
                }
                if (!$ok) {
                    $zonder[] = $rel;
                }
            }
        }
        $this->assertTrue($aantal >= 15, 'de patronen vinden bestanden (' . $aantal . ')');
        $this->assertSame([], $zonder, 'zonder declare(strict_types=1) als eerste statement: ' . implode(', ', $zonder));
    }

    public function testEenIntAlDatumWerktNogMetDeDatumHelpers(): void
    {
        // vroeger coerceerde strtotime() een int naar string; strikt moet dat expliciet blijven (het harnas vond dit)
        foreach ([0, 1, 7] as $waarde) {
            $this->assertSame(SQL::postDateOnly((string) $waarde), SQL::postDateOnly($waarde), "postDateOnly($waarde)");
            $this->assertSame(SQL::postDateTime((string) $waarde), SQL::postDateTime($waarde), "postDateTime($waarde)");
        }
        $this->assertSame('NULL', SQL::postDateOnly(null));
        $this->assertSame('NULL', SQL::postDateOnly(''));
    }

    public function testArrFieldZoektOokInEenArrayMetGetalSleutels(): void
    {
        // strtolower() kreeg een int-sleutel; strikt moet de sleutel eerst string worden
        $this->assertSame('b', Arr::field([1 => 'a', 'NAAM' => 'b'], 'naam'), 'hoofdletterongevoelige fallback met een numerieke sleutel ervoor');
        $this->assertSame('d', Arr::field([1, 2, 3], 'x', 'd'));
        $rs = new \ArrayObject([0 => 'x', 'Veld' => 'y']);
        $this->assertSame('y', Arr::field($rs, 'veld'));
    }

    public function testEenRecordSetRijMetNumeriekeSleutelsBlijftWerken(): void
    {
        // CaseArray zet de sleutels om naar kleine letters; een numerieke sleutel (kolomindex) is een int en moet eerst string worden
        class_exists(\App\Library\RecordSet::class);   // CaseArray staat in hetzelfde bestand
        $rij = new \App\Library\CaseArray(['Naam' => 'a', 0 => 'x']);
        $this->assertSame('a', $rij['NAAM']);
        $this->assertSame('x', $rij[0]);
        $this->assertTrue(isset($rij['naam']));
        $this->assertTrue(isset($rij[0]));
    }

    public function testEenNullUitEenRegexFoutWordtGeenTypeError(): void
    {
        // preg_replace() geeft null bij een regex-fout (bv. een backtrack-limiet); die weg moet de string houden
        $oud = ini_set('pcre.backtrack_limit', '10');
        try {
            $this->assertTrue(is_string(\App\Library\Str::slug(str_repeat('ab ', 200))));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $oud);
        }
    }
}
