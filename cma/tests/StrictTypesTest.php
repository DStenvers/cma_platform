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
require_once dirname(__DIR__) . '/autoload.php';

use App\Library\Arr;
use App\Library\SQL;

class StrictTypesTest extends TestCase
{
    /** Mappen/bestanden die strikt zijn (patronen relatief aan de repo-root). Een nieuwe omgezette map komt hier bij. */
    private const STRICT = [
        'cma/classes/*.php',
        'cma/classes/Services/*.php',
        'cma/classes/Sql/*.php',
        'cma/classes/Cron/*.php',
        'cma/api/*.php',
        'src/helpers/*.php',
    ];

    /** Bewust niet strikt, met reden. */
    private const UITZONDERINGEN = [
        'cma/classes/form_constants.php' => 'alleen define()-regels, geen functies of klassen: strict_types heeft hier geen werking',
        // Tijdelijk: de lijstrenderaars worden nog opgedeeld (punt 7 van de analyse); strict erbij tijdens die refactor geeft conflicten. Eerste
        // proef: ze geven htmlspecialchars() een int uit SQLite/MySQL-kolommen (Access levert strings); die casts horen bij de refactor.
        'cma/classes/Services/JsonFormService.php' => 'tijdelijk: wordt opgedeeld door de refactor van de lijstrenderaars; htmlspecialchars() krijgt ints uit niet-Access-kolommen',
        'cma/classes/Services/TableService.php' => 'tijdelijk: idem',
        'cma/classes/Services/SubformService.php' => 'tijdelijk: idem',
        'cma/classes/Services/TreeService.php' => 'tijdelijk: idem',
        'cma/classes/FormDataProvider.php' => 'tijdelijk: saveJsonFormRecord wordt opgedeeld; daarna omzetten',
        'src/helpers/ErrorHandler.php' => 'rendert fouten terwijl het systeem faalt: een TypeError daarbinnen (bv. preg_replace() dat null geeft op kapotte invoer) zou de oorspronkelijke fout maskeren',
    ];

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
        $this->assertTrue($aantal >= 100, 'de patronen vinden bestanden (' . $aantal . ')');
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

    public function testAssetVersionAccepteertOokGetallenInDeBestandslijst(): void
    {
        // clearstatcache() kreeg een int uit een lijst die uit JSON kwam (het harnas vond dit)
        $this->assertTrue(is_string(\Cma\AssetVersion::compute([1, 2, '/niet/aanwezig'])));
        $this->assertSame(\Cma\AssetVersion::compute(['1', '2']), \Cma\AssetVersion::compute([1, 2]));
    }

    public function testEenConnectieNaamAlsGetalGeeftDezelfdeFoutAlsVroeger(): void
    {
        // Een getal als verbindingsnaam was nooit geldig: 'niet geconfigureerd' (PDOException), geen TypeError uit de OLEDB-herkenning
        try {
            \App\Library\Database::getConnection(6);
            $this->fail('verwacht een uitzondering');
        } catch (\Throwable $e) {
            $this->assertFalse($e instanceof \TypeError, get_class($e) . ': ' . $e->getMessage());
        }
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
