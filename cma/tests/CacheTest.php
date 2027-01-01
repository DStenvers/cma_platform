<?php
/**
 * Unit tests for App\Library\Cache — FILE backend + pure logic only.
 *
 * Run with: php tests/TestRunner.php CacheTest
 *
 * The class supports redis / apcu / file backends, auto-selected in init().
 * We force the FILE backend by:
 *   - Application::set('cma_caching', true)      (caching enabled)
 *   - Application::set('cache_backend', 'file')  (skip redis/apcu auto-detect)
 *   - Application::set('cache_directory', <tmp>) (throwaway dir, never a real one)
 *
 * init() memoises the chosen backend in the private static $backend, so between
 * tests we reset ALL relevant static properties via reflection (resetStatics())
 * to force a clean lazy re-init against the fresh temp dir. No redis/apcu
 * extension is required or touched — this suite exercises only the file paths
 * and pure helpers.
 */

require_once __DIR__ . '/TestRunner.php';

use App\Library\Cache;

class CacheTest extends TestCase
{
    private string $tmpDir;
    /** @var mixed */
    private $savedApplication;

    public function setUp(): void
    {
        // Save whatever global config existed so we can restore it verbatim.
        $this->savedApplication = $GLOBALS['Application'] ?? null;

        $this->tmpDir = sys_get_temp_dir() . '/cache-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0755, true);

        // Fresh, minimal config forcing the file backend into our temp dir.
        $GLOBALS['Application'] = [];
        \App\Library\Application::set('cma_caching', true);
        \App\Library\Application::set('cache_backend', 'file');
        \App\Library\Application::set('cache_directory', $this->tmpDir);
        \App\Library\Application::set('cache_log_enabled', false);
        // De generatie van het geheugen (Cache::geheugenLegen()) in de tijdelijke map, niet in die van een site.
        \App\Library\DatabaseRelease::useRoot($this->tmpDir);

        $this->resetStatics();
    }

    public function tearDown(): void
    {
        $this->resetStatics();
        \App\Library\DatabaseRelease::useRoot(null);
        // Na deze klasse kijkt de cache weer zelf of APCu aanstaat (resetStatics() zet het voor de bestandspaden uit).
        $p = new \ReflectionProperty(Cache::class, 'apcuAan');
        $p->setAccessible(true);
        $p->setValue(null, null);

        // Restore global config exactly as it was.
        if ($this->savedApplication === null) {
            unset($GLOBALS['Application']);
        } else {
            $GLOBALS['Application'] = $this->savedApplication;
        }

        $this->rmrf($this->tmpDir);
    }

    /**
     * Reset Cache's private static state so init() re-runs cleanly each test.
     */
    private function resetStatics(): void
    {
        $reset = [
            'backend' => null,
            'redis' => null,
            'cacheDir' => null,
            'opruimenBekeken' => false,
            'enabled' => true,
            'hits' => 0,
            'misses' => 0,
            'logEnabled' => null,
            'invalidationFile' => null,
            'invalidationCache' => [],
            'lastInvalidationCheck' => 0,
            'geheugenHits' => 0,
            'geheugenMisses' => 0,
            'apcuAan' => false,   // de bestandspaden; een test die APCu wil, zet hem zelf aan
            'geheugenGeneratie' => null,
        ];
        foreach ($reset as $prop => $value) {
            $p = new \ReflectionProperty(Cache::class, $prop);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }
    }

    private function rmrf(string $path): void
    {
        if (!file_exists($path)) return;
        if (is_file($path) || is_link($path)) { @unlink($path); return; }
        foreach ((scandir($path) ?: []) as $e) {
            if ($e === '.' || $e === '..') continue;
            $this->rmrf($path . '/' . $e);
        }
        @rmdir($path);
    }

    /** Compute the on-disk path Cache uses for a key (mirrors getCacheFilepath). */
    private function fileForKey(string $key): string
    {
        $hash = md5($key);
        return $this->tmpDir . '/' . substr($hash, 0, 2) . '/' . $hash . '.cache';
    }

    // ---------------------------------------------------------------------
    // Backend selection
    // ---------------------------------------------------------------------

    public function testBackendIsFile(): void
    {
        $this->assertEquals('file', Cache::getBackend(), 'forced backend should be file');
    }

    public function testCachingIsEnabled(): void
    {
        $this->assertTrue(Cache::isEnabled());
    }

    // ---------------------------------------------------------------------
    // set / get round-trips for every value shape
    // ---------------------------------------------------------------------

    public function testSetGetString(): void
    {
        $this->assertTrue(Cache::set('k_str', 'hello world'));
        $this->assertEquals('hello world', Cache::get('k_str'));
    }

    public function testSetGetEmptyString(): void
    {
        Cache::set('k_empty', '');
        // '' !== null default, so it is a genuine stored value.
        $this->assertEquals('', Cache::get('k_empty', 'FALLBACK'));
    }

    public function testSetGetInt(): void
    {
        Cache::set('k_int', 42);
        $this->assertSame(42, Cache::get('k_int'));
    }

    public function testSetGetZeroInt(): void
    {
        Cache::set('k_zero', 0);
        $this->assertSame(0, Cache::get('k_zero', -1));
    }

    public function testSetGetFloat(): void
    {
        Cache::set('k_float', 3.14159);
        $this->assertSame(3.14159, Cache::get('k_float'));
    }

    public function testSetGetBooleanTrue(): void
    {
        Cache::set('k_true', true);
        $this->assertSame(true, Cache::get('k_true'));
    }

    public function testSetGetBooleanFalse(): void
    {
        // false must survive the getFile() `?? $default` (it does; only null trips it).
        Cache::set('k_false', false);
        $this->assertSame(false, Cache::get('k_false', 'FALLBACK'));
    }

    public function testSetGetArray(): void
    {
        $arr = ['a' => 1, 'b' => 2, 'c' => 3];
        Cache::set('k_arr', $arr);
        $this->assertEquals($arr, Cache::get('k_arr'));
    }

    public function testSetGetNestedArray(): void
    {
        $nested = [
            'level1' => [
                'level2' => [
                    'level3' => ['deep' => 'value', 'nums' => [1, 2, 3]],
                ],
                'sibling' => 'x',
            ],
            'top' => 99,
        ];
        Cache::set('k_nested', $nested);
        $this->assertEquals($nested, Cache::get('k_nested'));
    }

    public function testSetGetUnicode(): void
    {
        $unicode = 'café ☕ 日本語 — Ærøskøbing № 5';
        Cache::set('k_uni', $unicode);
        $this->assertEquals($unicode, Cache::get('k_uni'));
    }

    // ---------------------------------------------------------------------
    // misses / defaults
    // ---------------------------------------------------------------------

    public function testGetMissingReturnsNullByDefault(): void
    {
        $this->assertNull(Cache::get('does_not_exist'));
    }

    public function testGetMissingReturnsProvidedDefault(): void
    {
        $this->assertEquals('DEFAULT', Cache::get('does_not_exist', 'DEFAULT'));
    }

    // ---------------------------------------------------------------------
    // overwrite
    // ---------------------------------------------------------------------

    public function testOverwriteExistingKey(): void
    {
        Cache::set('k_over', 'first');
        $this->assertEquals('first', Cache::get('k_over'));
        Cache::set('k_over', 'second');
        $this->assertEquals('second', Cache::get('k_over'));
    }

    // ---------------------------------------------------------------------
    // delete
    // ---------------------------------------------------------------------

    public function testDeleteRemovesKey(): void
    {
        Cache::set('k_del', 'value');
        $this->assertTrue(Cache::delete('k_del'));
        $this->assertNull(Cache::get('k_del'));
    }

    public function testDeleteMissingKeyReturnsTrue(): void
    {
        // File backend treats a non-existent file as already-deleted (returns true).
        $this->assertTrue(Cache::delete('never_existed'));
    }

    // ---------------------------------------------------------------------
    // has
    // ---------------------------------------------------------------------

    public function testHasTrueForStoredKey(): void
    {
        Cache::set('k_has', 'value');
        $this->assertTrue(Cache::has('k_has'));
    }

    public function testHasFalseForMissingKey(): void
    {
        $this->assertFalse(Cache::has('k_absent'));
    }

    public function testHasFalseAfterDelete(): void
    {
        Cache::set('k_hd', 'value');
        Cache::delete('k_hd');
        $this->assertFalse(Cache::has('k_hd'));
    }

    // ---------------------------------------------------------------------
    // clear
    // ---------------------------------------------------------------------

    public function testClearEmptiesCache(): void
    {
        Cache::set('k1', 'a');
        Cache::set('k2', 'b');
        Cache::set('k3', 'c');
        $this->assertTrue(Cache::clear());
        $this->assertNull(Cache::get('k1'));
        $this->assertNull(Cache::get('k2'));
        $this->assertNull(Cache::get('k3'));
    }

    // ---------------------------------------------------------------------
    // clearPrefix — the retrieve() counterpart of VBScript Cache_Clear()
    // ---------------------------------------------------------------------

    public function testClearPrefixRemovesRetrieveSiblings(): void
    {
        // retrieve() stores under 'cache_' . identifier
        Cache::set('cache_PDO_deelname_details_12_ab12cd34', [['bPauze' => 1]]);
        Cache::set('cache_PDO_deelname_details_12_ef56ab78', [['bPauze' => 1]]);
        Cache::set('cache_PDO_deelname_details_13_ab12cd34', [['bPauze' => 0]]);
        $this->assertTrue(Cache::clearPrefix('PDO_deelname_details_12_'));
        $this->assertFalse(Cache::has('cache_PDO_deelname_details_12_ab12cd34'));
        $this->assertFalse(Cache::has('cache_PDO_deelname_details_12_ef56ab78'));
        $this->assertTrue(Cache::has('cache_PDO_deelname_details_13_ab12cd34'), 'another identifier stays');
    }

    public function testClearPrefixWistOokDeBestandenVanRetrieveFromFile(): void
    {
        // De rechten staan via retrieveFromFile() óók in een bestand; bleef dat staan, dan las het volgende verzoek het oude weer in.
        foreach (['CMA_access_5_10', 'cma_ACCESS_everyone_10', 'CMA_form_rights_5_3', 'CMA_accessoire'] as $id) {
            file_put_contents($this->tmpDir . '/' . $id . '.cache', serialize([['x' => 1]]));
        }
        Cache::clearPrefix('CMA_access_');
        $this->assertFalse(is_file($this->tmpDir . '/CMA_access_5_10.cache'));
        $this->assertFalse(is_file($this->tmpDir . '/cma_ACCESS_everyone_10.cache'), 'ongeacht hoofdletters');
        $this->assertTrue(is_file($this->tmpDir . '/CMA_form_rights_5_3.cache'));
        $this->assertTrue(is_file($this->tmpDir . '/CMA_accessoire.cache'), 'alleen wat met het voorvoegsel begint');
    }

    public function testRetrieveFromFileBewaartOokLeegRetrieveNiet(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE t (a INTEGER)');
        $this->assertCount(0, Cache::retrieveFromFile('CMA_access_9_10', $pdo, 'SELECT a FROM t'));
        $this->assertSame([], unserialize((string) file_get_contents($this->tmpDir . '/CMA_access_9_10.cache')), 'geen rechten is ook een uitkomst');
        $pdo->exec('INSERT INTO t VALUES (1)');
        $this->assertCount(0, Cache::retrieveFromFile('CMA_access_9_10', $pdo, 'SELECT a FROM t'), 'uit de cache, tot clearPrefix');
        Cache::clearPrefix('CMA_access_9_');
        $this->assertCount(1, Cache::retrieveFromFile('CMA_access_9_10', $pdo, 'SELECT a FROM t'));

        // retrieve() bewaart een lege uitkomst niet: de site wist daar niet overal na een wijziging.
        $pdo->exec('CREATE TABLE u (a INTEGER)');
        Cache::retrieve('PDO_leeg', $pdo, 'SELECT a FROM u');
        $this->assertFalse(Cache::has('cache_PDO_leeg'));
    }

    public function testClearPrefixIsCaseInsensitive(): void
    {
        Cache::set('cache_PDO_pauze_7', [[1]]);
        Cache::clearPrefix('pdo_PAUZE_');
        $this->assertFalse(Cache::has('cache_PDO_pauze_7'));
    }

    public function testClearPrefixLeavesKeysOutsideRetrieve(): void
    {
        // A plain set() key with the same text is not a retrieve() result.
        Cache::set('PDO_pauze_7', 'eigen');
        Cache::set('cache_PDO_pauze_7', [[1]]);
        Cache::clearPrefix('PDO_pauze_');
        $this->assertSame('eigen', Cache::get('PDO_pauze_7'));
        $this->assertFalse(Cache::has('cache_PDO_pauze_7'));
    }

    public function testClearPrefixLeestAlleenHetBeginVanEenGrootBestand(): void
    {
        // Een grote waarde (veel rijen): de sleutel staat vooraan en wordt daar gelezen; een sleutel met " en ; erin blijft heel.
        $groot = array_fill(0, 3000, ['naam' => str_repeat('x', 40), 'id' => 1]);
        Cache::set('cache_PDO_deelnemers_lijst_"a;b"', $groot);
        Cache::set('cache_PDO_deelnemers_count_9', [[12]]);
        Cache::set('cache_PDO_opleidingen_9', [[1]]);
        $this->assertTrue(Cache::clearPrefix('PDO_deelnemers_'));
        $this->assertFalse(Cache::has('cache_PDO_deelnemers_lijst_"a;b"'));
        $this->assertFalse(Cache::has('cache_PDO_deelnemers_count_9'));
        $this->assertTrue(Cache::has('cache_PDO_opleidingen_9'), 'een andere sleutel blijft');
        $m = new \ReflectionMethod(Cache::class, 'fileKey');
        $m->setAccessible(true);
        $pad = sys_get_temp_dir() . '/cachetest_oud_' . getmypid() . '.cache';
        file_put_contents($pad, serialize(['value' => 1, 'key' => 'cache_oud']));   // sleutel niet vooraan: het hele bestand
        $this->assertSame('cache_oud', $m->invoke(null, $pad));
        file_put_contents($pad, 'geen cache');
        $this->assertNull($m->invoke(null, $pad));
        @unlink($pad);
    }

    public function testClearLaatAndereBestandenInDeCachemapStaan(): void
    {
        // De cachemap van een site (.cache) bevat ook pdf's, sync-hashes, slotbestanden en een eigen map db (twee hextekens!): clear() en
        // clearPrefix('') wissen alleen de eigen cachebestanden.
        Cache::set('k1', 'a');
        Cache::set('cache_PDO_x', [[1]]);
        $eigen = [
            $this->tmpDir . '/generatedPDF/verslag.pdf',
            $this->tmpDir . '/stb_sync_hash/bestand.hash',
            $this->tmpDir . '/db/schrijven_00a781c7b617.stamp',
            $this->tmpDir . '/opl_menu_123.cache',
            $this->tmpDir . '/ab/geen_md5_naam.cache',
        ];
        foreach ($eigen as $pad) {
            @mkdir(dirname($pad), 0755, true);
            file_put_contents($pad, 'x');
        }
        @mkdir($this->tmpDir . '/de', 0755, true); // een lege eigen map met de vorm van een cachesubmap
        $this->assertTrue(Cache::clear());
        $this->assertNull(Cache::get('k1'));
        $this->assertFalse(Cache::has('cache_PDO_x'));
        foreach ($eigen as $pad) {
            $this->assertTrue(is_file($pad), 'blijft staan: ' . substr($pad, strlen($this->tmpDir)));
        }
        $this->assertTrue(is_dir($this->tmpDir . '/de'), 'een lege eigen map blijft staan');
        Cache::set('k2', 'b');
        $this->assertTrue(Cache::clearPrefix(''));
        $this->assertNull(Cache::get('k2'));
        foreach ($eigen as $pad) {
            $this->assertTrue(is_file($pad), 'clearPrefix(\'\') laat staan: ' . substr($pad, strlen($this->tmpDir)));
        }
    }

    public function testClearPrefixEmptyClearsEverything(): void
    {
        Cache::set('k1', 'a');
        Cache::set('cache_PDO_x', [[1]]);
        $this->assertTrue(Cache::clearPrefix(''));
        $this->assertNull(Cache::get('k1'));
        $this->assertFalse(Cache::has('cache_PDO_x'));
    }

    // ---------------------------------------------------------------------
    // TTL / expiry
    // ---------------------------------------------------------------------

    public function testLongTtlPersistsWithinTest(): void
    {
        Cache::set('k_long', 'still-here', 3600);
        $this->assertEquals('still-here', Cache::get('k_long'));
        $this->assertTrue(Cache::has('k_long'));
    }

    public function testNullTtlUsesDefaultAndPersists(): void
    {
        Cache::set('k_defttl', 'default-ttl', null);
        $this->assertEquals('default-ttl', Cache::get('k_defttl'));
    }

    public function testShortTtlExpires(): void
    {
        Cache::set('k_ttl', 'temporary', 1);
        // Present immediately.
        $this->assertEquals('temporary', Cache::get('k_ttl'));
        // Wait past expiry (expires = time()+1; getFile drops when expires < time()).
        sleep(2);
        $this->assertNull(Cache::get('k_ttl'), 'value should be gone after TTL');
        $this->assertFalse(Cache::has('k_ttl'), 'has() should be false after TTL');
    }

    // ---------------------------------------------------------------------
    // disabled caching
    // ---------------------------------------------------------------------

    public function testDisabledCacheReturnsDefaultOnGet(): void
    {
        Cache::set('k_en', 'value');
        Cache::setEnabled(false);
        $this->assertFalse(Cache::isEnabled());
        $this->assertEquals('MISS', Cache::get('k_en', 'MISS'));
    }

    public function testDisabledCacheSetReturnsFalse(): void
    {
        Cache::setEnabled(false);
        $this->assertFalse(Cache::set('k_dis', 'value'));
    }

    // ---------------------------------------------------------------------
    // stats
    // ---------------------------------------------------------------------

    public function testStatsCountHitsAndMisses(): void
    {
        Cache::resetStats();
        Cache::set('k_stat', 'v');
        Cache::get('k_stat');        // hit
        Cache::get('missing_stat');  // miss
        $stats = Cache::getStats();
        $this->assertEquals(1, $stats['hits']);
        $this->assertEquals(1, $stats['misses']);
        $this->assertEquals(2, $stats['total']);
    }

    /** De kaart Cache prestaties: de tellers van APCu lopen door, ook als de tellers van het verzoek op nul beginnen. */
    public function testStatusGeeftDeDoorlopendeTellersVanApcu(): void
    {
        $this->assertFalse(isset(Cache::getStatus()['apcu']), 'zonder APCu geen cijfers');
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            return;   // geen APCu in deze PHP (op de opdrachtregel: apc.enable_cli=1)
        }
        (new \ReflectionProperty(Cache::class, 'apcuAan'))->setValue(null, true);
        $voor = Cache::getStatus()['apcu'];
        $sleutel = 'proef_' . bin2hex(random_bytes(6));
        apcu_store($sleutel, 1);
        apcu_fetch($sleutel);
        apcu_fetch($sleutel . '_niet');
        apcu_delete($sleutel);
        Cache::resetStats();   // een nieuw verzoek
        $na = Cache::getStatus()['apcu'];
        $this->assertEquals([$voor['hits'] + 1, $voor['misses'] + 1], [$na['hits'], $na['misses']], 'treffers en missers lopen door');
        $this->assertTrue($na['sinds'] > 0 && $na['sinds'] <= time(), 'sinds wanneer er geteld is');
    }

    /** De lijst naast de grafiek op de kaart Cache prestaties: per soort geteld, zonder zelf treffers of missers te maken. */
    public function testMissersPerSoort(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->assertSame([], Cache::apcuMissers(), 'zonder APCu geen lijst');
            return;   // geen APCu in deze PHP (op de opdrachtregel: apc.enable_cli=1)
        }
        $this->zetApcu(true);
        Cache::apcuMissers();   // wat eerdere tests lazen, is nu opgeteld
        $voor = Cache::getStatus()['apcu'];
        foreach ([1, 2, 3] as $id) {
            Cache::geheugenLees('proefvaak_' . $id);
        }
        Cache::geheugenLees('proefeens_1');
        Cache::geheugenBewaar('proefraak_1', 'x', 60);
        Cache::geheugenLees('proefraak_1');
        $lijst = array_column(Cache::apcuMissers(1000), null, 'naam');
        $na = Cache::getStatus()['apcu'];
        $this->assertEquals(['naam' => 'proefvaak', 'hits' => 0, 'misses' => 3], $lijst['proefvaak'] ?? null, 'drie sleutels, één soort');
        $this->assertEquals(['naam' => 'proefeens', 'hits' => 0, 'misses' => 1], $lijst['proefeens'] ?? null);
        $this->assertFalse(isset($lijst['proefraak']), 'een soort zonder misser staat er niet in');
        $this->assertEquals([1, 4], [$na['hits'] - $voor['hits'], $na['misses'] - $voor['misses']], 'het tellen zelf telt niet mee');
        $namen = array_keys($lijst);
        $this->assertTrue(array_search('proefvaak', $namen, true) < array_search('proefeens', $namen, true), 'de meeste missers eerst');
        Cache::geheugenLees('proefvaak_4');
        $this->assertSame(4, array_column(Cache::apcuMissers(1000), null, 'naam')['proefvaak']['misses'], 'een volgend request telt door');
        $this->assertSame(1, count(Cache::apcuMissers(1)));
        $per = static fn(): array => array_column(Cache::apcuMissers(1000), 'misses', 'naam');
        $eerst = $per();
        Cache::geheugenLees('jfl_proef_a_raw');
        Cache::geheugenLees('jfl_proefb_raw');
        $this->assertSame(($eerst['jfl_raw'] ?? 0) + 2, $per()['jfl_raw'] ?? null, 'alle formulieren samen zijn één soort');
        Cache::geheugenWeg('proefraak_1');
        foreach (new \APCUIterator('/^cachetel:.*:proef(vaak|eens|raak)$/') as $teller) {
            apcu_delete($teller['key']);
        }
    }

    // ---------------------------------------------------------------------
    // error handling — corrupt / unwritable
    // ---------------------------------------------------------------------

    public function testCorruptCacheFileReturnsDefaultAndDoesNotFatal(): void
    {
        Cache::set('k_corrupt', 'good-value');
        // Overwrite the on-disk file with unserializable garbage.
        $file = $this->fileForKey('k_corrupt');
        $this->assertTrue(file_exists($file), 'sanity: cache file should exist');
        file_put_contents($file, 'this is not valid serialized php {{{');

        $this->assertEquals('FALLBACK', Cache::get('k_corrupt', 'FALLBACK'));
        // has() must also cope with the corrupt file (unserialize false -> false).
        $this->assertFalse(Cache::has('k_corrupt'));
    }

    public function testSetToUnwritablePathFailsSafe(): void
    {
        // Force setFile()'s fopen('w') to fail by planting a DIRECTORY where the
        // cache file for this key is expected. fopen() on a dir returns false,
        // and setFile() returns false rather than throwing.
        $file = $this->fileForKey('k_block');
        mkdir(dirname($file), 0755, true);
        mkdir($file, 0755, true); // the file path is now a directory

        $this->assertFalse(Cache::set('k_block', 'value'), 'set should fail safe, not throw');
    }

    // ---------------------------------------------------------------------
    // raw file helpers (saveFile / loadFile / clearFile / clearAllFiles)
    // ---------------------------------------------------------------------

    public function testSaveAndLoadFileRoundTrip(): void
    {
        $this->assertTrue(Cache::saveFile('report1', "line-a\nline-b"));
        $this->assertEquals("line-a\nline-b", Cache::loadFile('report1'));
    }

    public function testLoadFileMissingReturnsNull(): void
    {
        $this->assertNull(Cache::loadFile('no_such_report'));
    }

    public function testLoadFileStripsBom(): void
    {
        // saveFile stores raw content; write a BOM-prefixed file directly.
        Cache::saveFile('bomfile', "\xEF\xBB\xBF" . 'content');
        $this->assertEquals('content', Cache::loadFile('bomfile'));
    }

    public function testClearFileRemovesIt(): void
    {
        Cache::saveFile('to_clear', 'data');
        $this->assertTrue(Cache::clearFile('to_clear'));
        $this->assertNull(Cache::loadFile('to_clear'));
    }

    public function testClearFileMissingReturnsTrue(): void
    {
        $this->assertTrue(Cache::clearFile('absent_file'));
    }

    public function testClearAllFilesRemovesRootCacheFiles(): void
    {
        Cache::saveFile('af1', 'a');
        Cache::saveFile('af2', 'b');
        $this->assertTrue(Cache::clearAllFiles());
        $this->assertNull(Cache::loadFile('af1'));
        $this->assertNull(Cache::loadFile('af2'));
    }

    // ---------------------------------------------------------------------
    // saveFile/loadFile met een stand: één bestand, de stand erin
    // ---------------------------------------------------------------------

    public function testLoadFileMetStandAlleenBijDezelfdeStand(): void
    {
        $this->assertTrue(Cache::saveFile('menu_4711', "<ul>\n<li>a</li>\n</ul>", '2026-12-18 9'));
        $this->assertEquals("<ul>\n<li>a</li>\n</ul>", Cache::loadFile('menu_4711', '2026-12-18 9'));
        $this->assertNull(Cache::loadFile('menu_4711', '2026-12-18 10'), 'een andere stand is een misser');
        Cache::saveFile('menu_4711', '<ul>nieuw</ul>', '2026-12-18 10');
        $this->assertEquals('<ul>nieuw</ul>', Cache::loadFile('menu_4711', '2026-12-18 10'));
        $this->assertCount(1, glob($this->tmpDir . '/menu_4711*.cache') ?: [], 'een nieuwe stand overschrijft hetzelfde bestand');
    }

    public function testLoadFileMetStandLeegEnZonderStand(): void
    {
        Cache::saveFile('snel', '', 'x');
        $this->assertSame('', Cache::loadFile('snel', 'x'), 'lege inhoud is geen misser');
        Cache::saveFile('zonder', 'oud formaat');
        $this->assertNull(Cache::loadFile('zonder', 'x'), 'een bestand zonder stand is een misser');
        $this->assertEquals('oud formaat', Cache::loadFile('zonder'), 'zonder stand gevraagd: de inhoud');
        Cache::saveFile('regel', 'a', "x\ny");
        $this->assertEquals('a', Cache::loadFile('regel', "x\ny"), 'een regeleinde in de stand breekt het bestand niet');
    }

    // ---------------------------------------------------------------------
    // inventaris / legenSoort / verlopenOpruimen (het Cache-scherm)
    // ---------------------------------------------------------------------

    public function testSleutelVoorvoegsel(): void
    {
        $this->assertEquals('login_context', Cache::sleutelVoorvoegsel('login_context_49'));
        $this->assertEquals('opl_menu', Cache::sleutelVoorvoegsel('opl_menu__49_7873__0_07cd'));
        $this->assertEquals('opl_menu_snel', Cache::sleutelVoorvoegsel('opl_menu_snel__49'));
        $this->assertEquals('forms_edit', Cache::sleutelVoorvoegsel('forms:edit:12'));
        $this->assertEquals('(zonder naam)', Cache::sleutelVoorvoegsel('123'));
        $this->assertEquals('(zonder naam)', Cache::sleutelVoorvoegsel(''));
    }

    public function testInventarisTeltPerSoort(): void
    {
        Cache::set('login_context_1', 'a', 3600);
        Cache::set('login_context_2', 'b', 3600);
        Cache::set('nieuws_lijst_3', 'c', -10);
        Cache::saveFile('opl_menu__1_x', 'm');
        mkdir($this->tmpDir . '/stb_sync');
        file_put_contents($this->tmpDir . '/stb_sync/_nachtrun.lock', '1');
        mkdir($this->tmpDir . '/twig/ab', 0755, true);
        file_put_contents($this->tmpDir . '/twig/ab/t.php', '<?php');
        $soorten = [];
        foreach (Cache::inventaris()['soorten'] as $s) {
            $soorten[$s['id']] = $s;
        }
        $this->assertEquals(2, $soorten['item:login_context']['aantal'] ?? 0);
        $this->assertEquals(1, $soorten['item:nieuws_lijst']['verlopen'] ?? 0, 'verlopen item geteld');
        $this->assertEquals(1, $soorten['bestand:opl_menu']['aantal'] ?? 0);
        $this->assertFalse($soorten['map:stb_sync']['legen'] ?? true, 'een map van de site legen mag niet');
        $this->assertTrue($soorten['map:twig']['legen'] ?? false, 'de twig-map is van de cache');
        $this->assertFalse($soorten['los:cache_invalidation.json']['legen'] ?? false, 'de invalidatiesignalen niet los legen');
    }

    public function testLegenSoortEnVerlopenOpruimen(): void
    {
        Cache::set('login_context_1', 'a', 3600);
        Cache::set('nieuws_lijst_3', 'c', -10);
        Cache::set('nieuws_lijst_4', 'd', 3600);
        Cache::saveFile('opl_menu__1_x', 'm');
        Cache::saveFile('opl_selectie_1', 's');
        $this->assertEquals(1, Cache::verlopenOpruimen());
        $this->assertEquals('d', Cache::get('nieuws_lijst_4'), 'een geldig item blijft');
        $this->assertEquals(1, Cache::legenSoort('item:login_context'));
        $this->assertNull(Cache::get('login_context_1'));
        $this->assertEquals(1, Cache::legenSoort('bestand:opl_menu'));
        $this->assertNull(Cache::loadFile('opl_menu__1_x'));
        $this->assertEquals('s', Cache::loadFile('opl_selectie_1'), 'een andere soort blijft');
        mkdir($this->tmpDir . '/stb_sync');
        $geweigerd = 0;
        foreach (['map:stb_sync', 'los:cache_invalidation.json', 'item:', 'onzin:x', 'map:../x'] as $id) {
            try {
                Cache::legenSoort($id);
            } catch (\InvalidArgumentException $e) {
                $geweigerd++;
            }
        }
        $this->assertEquals(5, $geweigerd, 'site-mappen, losse bestanden en onbekende soorten worden geweigerd');
    }

    public function testVerlopenItemsGaanEensPerEtmaalVanzelfWeg(): void
    {
        $opruimen = new \ReflectionProperty(Cache::class, 'opruimenBekeken');
        $merk = $this->tmpDir . '/.verlopen_opgeruimd';
        Cache::set('a_1', 'x', 3600);
        $this->assertTrue(is_file($merk), 'het eerste bewaren zet het merkteken');
        touch($merk, time() - 3600);
        $opruimen->setValue(null, false);
        Cache::set('a_2', 'x', 3600);
        clearstatcache();
        $this->assertTrue(filemtime($merk) < time() - 3000, 'binnen het etmaal niet opnieuw');
        touch($merk, time() - 90000);
        $opruimen->setValue(null, false);
        Cache::set('a_3', 'x', 3600);
        clearstatcache();
        $this->assertTrue(filemtime($merk) > time() - 60, 'na een etmaal wel');
        $namen = array_map(static fn(array $s): string => $s['id'], Cache::inventaris()['soorten']);
        $this->assertEquals([], array_values(array_filter($namen, static fn(string $n): bool => str_contains($n, 'verlopen_opgeruimd'))), 'het merkteken is geen cache-soort');
    }

    public function testVerloopdatumUitHetEindVanHetBestand(): void
    {
        $verloopt = new \ReflectionMethod(Cache::class, 'fileVerloopt');
        $pad = new \ReflectionMethod(Cache::class, 'getCacheFilepath');
        // Een waarde die zelf op het eind van een cachebestand lijkt, mag de verloopdatum niet bepalen.
        Cache::set('b_1', 's:7:"expires";i:1;s:7:"created";i:1;}', 3600);
        $this->assertTrue($verloopt->invoke(null, $pad->invoke(null, 'b_1')) > time() + 3000);
        $oud = $this->tmpDir . '/oud.cache';
        file_put_contents($oud, serialize(['expires' => 5, 'value' => 'v']));
        $this->assertEquals(5, $verloopt->invoke(null, $oud), 'een andere volgorde: het hele bestand');
        file_put_contents($oud, 'onzin');
        $this->assertNull($verloopt->invoke(null, $oud));
    }

    public function testItemBestandenLegenLaatDeSiteStaan(): void
    {
        Cache::set('login_context_1', 'a', 3600);
        Cache::set('nieuws_lijst_4', 'd', 3600);
        mkdir($this->tmpDir . '/stb_sync');
        file_put_contents($this->tmpDir . '/stb_sync/_nachtrun.lock', '1');
        mkdir($this->tmpDir . '/db');
        file_put_contents($this->tmpDir . '/db/schrijven_ab.stamp', '1');
        $uit = Cache::itemBestandenLegen();
        $this->assertEquals(2, $uit['aantal']);
        $this->assertNull(Cache::get('login_context_1'));
        $this->assertTrue(is_file($this->tmpDir . '/stb_sync/_nachtrun.lock'), 'een slotbestand van de site blijft');
        $this->assertTrue(is_file($this->tmpDir . '/db/schrijven_ab.stamp'), 'een map met de vorm van een cachemap (db) blijft heel');
    }

    // ---------------------------------------------------------------------
    // cross-instance invalidation (file-based, single process)
    // ---------------------------------------------------------------------

    public function testSetGetWithInvalidationRoundTrip(): void
    {
        $this->assertTrue(Cache::setWithInvalidation('iv_k', 'payload', 'forms'));
        $this->assertEquals('payload', Cache::getWithInvalidation('iv_k', 'forms', 'DEF'));
    }

    public function testInvalidateGroupExpiresEarlierEntries(): void
    {
        Cache::setWithInvalidation('iv_stale', 'old', 'forms');
        usleep(2000); // ensure invalidation timestamp is strictly later than createdAt
        $this->assertTrue(Cache::invalidateGroup('forms'));
        // Entry created before the invalidation is now considered stale.
        $this->assertEquals('DEF', Cache::getWithInvalidation('iv_stale', 'forms', 'DEF'));
    }

    public function testInvalidateGroupDoesNotAffectOtherGroups(): void
    {
        Cache::setWithInvalidation('iv_other', 'keep', 'menu');
        usleep(2000);
        Cache::invalidateGroup('forms'); // different group
        $this->assertEquals('keep', Cache::getWithInvalidation('iv_other', 'menu', 'DEF'));
    }

    public function testInvalidationSignalFileIsWritten(): void
    {
        Cache::invalidateGroup('security');
        $signalFile = $this->tmpDir . '/cache_invalidation.json';
        $this->assertTrue(file_exists($signalFile), 'invalidation signal file should be written');
        $data = json_decode(file_get_contents($signalFile), true);
        $this->assertArrayHasKey('security', $data);
    }

    // ---------------------------------------------------------------------
    // Documented quirk: storing NULL is lossy (getFile uses `?? $default`).
    // Not asserting this is "correct" — pinning current behaviour so a future
    // change is noticed. See report / suspected-bug note.
    // ---------------------------------------------------------------------

    public function testStoringNullIsLossyReturnsDefault(): void
    {
        Cache::set('k_null', null);
        // has() reports true (file exists, not expired)...
        $this->assertTrue(Cache::has('k_null'));
        // ...but get() cannot distinguish a stored null from a miss.
        $this->assertEquals('DEFAULT', Cache::get('k_null', 'DEFAULT'));
        $this->assertNull(Cache::get('k_null'));
    }

    // ---------------------------------------------------------------------
    // snel(): de snelste opslag die er is, tot het bestand toe
    // ---------------------------------------------------------------------

    private function zetApcu(bool $aan): void
    {
        $p = new \ReflectionProperty(Cache::class, 'apcuAan');
        $p->setAccessible(true);
        $p->setValue(null, $aan);
    }

    public function testSnelZonderGeheugenBewaartInHetBestand(): void
    {
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return ['a' => 1]; };
        $this->assertEquals(['a' => 1], Cache::snel('snel_t1', $maak));
        $this->assertEquals(['a' => 1], Cache::snel('snel_t1', $maak));
        $this->assertSame(1, $keer, 'de tweede keer uit het cachebestand, zonder opnieuw te rekenen');
    }

    public function testSnelBewaartOokNullFalseEnLeeg(): void
    {
        foreach (['n' => null, 'f' => false, 'l' => [], 'nul' => 0, 'leeg' => ''] as $naam => $waarde) {
            $keer = 0;
            $maak = function () use (&$keer, $waarde) { $keer++; return $waarde; };
            Cache::snel('snel_t2_' . $naam, $maak);
            $this->assertSame($waarde, Cache::snel('snel_t2_' . $naam, $maak), $naam . ': de bewaarde waarde zelf');
            $this->assertSame(1, $keer, $naam . ': een bewaarde ' . var_export($waarde, true) . ' is een treffer, geen misser');
        }
    }

    public function testSnelZonderBestandRekentZonderGeheugenElkeKeer(): void
    {
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return 'x'; };
        Cache::snel('snel_t3', $maak, 60, false);
        Cache::snel('snel_t3', $maak, 60, false);
        $this->assertSame(2, $keer, 'alleen geheugen gevraagd en er is geen geheugen: gewoon rekenen');
    }

    public function testSnelMetDeCacheUitRekentAltijd(): void
    {
        \App\Library\Application::set('cma_caching', false);
        $this->resetStatics();
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return 'x'; };
        Cache::snel('snel_t4', $maak);
        Cache::snel('snel_t4', $maak);
        $this->assertSame(2, $keer);
    }

    public function testSnelWegHaaltDeUitkomstWeg(): void
    {
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return 'x'; };
        Cache::snel('snel_t5', $maak);
        Cache::snelWeg('snel_t5');
        Cache::snel('snel_t5', $maak);
        $this->assertSame(2, $keer, 'na snelWeg() opnieuw gerekend');
    }

    public function testSnelSleutelStaatLosVanGewoneSleutels(): void
    {
        Cache::snel('snel_t6', fn() => 'van snel');
        $this->assertNull(Cache::get('snel_t6'), 'snel() gebruikt een eigen sleutel met de map van de site, niet de kale naam');
    }

    public function testApcuGekozenMaarUitgezetValtTerugOpBestanden(): void
    {
        \App\Library\Application::set('cache_backend', 'apcu');
        $this->resetStatics();
        $this->zetApcu(false);
        $this->assertEquals('file', Cache::getBackend(), 'APCu geladen maar uit (apc.enabled=0): anders mist elke vraag');
    }

    public function testGeheugenZonderApcuMistAltijd(): void
    {
        $this->assertFalse(Cache::geheugenBewaar('g_t1', 'x'));
        $gevonden = true;
        $this->assertNull(Cache::geheugenLees('g_t1', $gevonden));
        $this->assertFalse($gevonden);
    }

    public function testGeheugenLegenSchrijftEenNieuweGeneratie(): void
    {
        $bestand = Cache::geheugenGeneratieBestand();
        $this->assertSame($this->tmpDir . DIRECTORY_SEPARATOR . '.cache' . DIRECTORY_SEPARATOR . 'geheugen_generatie', $bestand);
        $this->assertFalse(is_file($bestand));
        $this->assertTrue(Cache::geheugenLegen(), 'zonder APCu: alleen het bestand, en dat lukt');
        $eerste = (string) file_get_contents($bestand);
        $this->assertNotEquals('', $eerste);
        usleep(2000);
        $this->assertTrue(Cache::geheugenLegen());
        $this->assertNotEquals($eerste, (string) file_get_contents($bestand), 'elke keer een nieuwe generatie');
    }

    public function testNaGeheugenLegenVindtEenAnderProcesZijnKopieNietMeer(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->assertTrue(true, 'geen APCu in deze PHP (op de opdrachtregel: apc.enable_cli=1)');
            return;
        }
        $this->zetApcu(true);
        $this->assertTrue(Cache::geheugenBewaar('gen_t1', 'oud', 60));
        $gevonden = false;
        $this->assertSame('oud', Cache::geheugenLees('gen_t1', $gevonden));
        $this->assertTrue($gevonden);
        // Een ander proces legt het geheugen leeg: het schrijft een nieuwe generatie. Dit proces leest die bij zijn volgende request
        // (de generatie geldt per request); zijn APCu heeft de oude kopie nog, onder de oude generatie.
        @mkdir(dirname(Cache::geheugenGeneratieBestand()), 0775, true);
        file_put_contents(Cache::geheugenGeneratieBestand(), 'ander-proces');
        $p = new \ReflectionProperty(Cache::class, 'geheugenGeneratie');
        $p->setAccessible(true);
        $p->setValue(null, null);
        $this->assertNull(Cache::geheugenLees('gen_t1', $gevonden));
        $this->assertFalse($gevonden, 'een nieuwe generatie: de oude kopie telt niet meer');
        Cache::geheugenBewaar('gen_t1', 'nieuw', 60);
        $this->assertSame('nieuw', Cache::geheugenLees('gen_t1', $gevonden));
        Cache::geheugenWeg('gen_t1');
    }

    public function testEenLeegGeheugenLeestEerstHetGedeeldeBestand(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->assertTrue(true, 'geen APCu in deze PHP (op de opdrachtregel: apc.enable_cli=1)');
            return;
        }
        $this->zetApcu(true);
        Cache::snelWeg('snel_t8');
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return ['uit' => 'rekenen']; };
        Cache::snel('snel_t8', $maak, 60);
        // een ander php-proces: zijn eigen geheugen is leeg, het cachebestand delen ze
        Cache::geheugenWeg('snel_t8');
        $this->assertEquals(['uit' => 'rekenen'], Cache::snel('snel_t8', $maak, 60));
        $this->assertSame(1, $keer, 'geheugen leeg: eerst het gedeelde bestand, niet opnieuw rekenen');
        $gevonden = false;
        $this->assertEquals(['uit' => 'rekenen'], Cache::geheugenLees('snel_t8', $gevonden));
        $this->assertTrue($gevonden, 'wat uit het bestand kwam, staat daarna ook in het geheugen');
        Cache::snelWeg('snel_t8');
    }

    public function testGeheugenMetApcuTeltApart(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->assertTrue(true, 'geen APCu in deze PHP (op de opdrachtregel: apc.enable_cli=1)');
            return;
        }
        $this->zetApcu(true);
        $keer = 0;
        $maak = function () use (&$keer) { $keer++; return 'x'; };
        Cache::snelWeg('snel_t7');
        Cache::snel('snel_t7', $maak);
        Cache::snel('snel_t7', $maak);
        $this->assertSame(1, $keer, 'de tweede keer uit het geheugen');
        $stats = Cache::requestStats();
        $this->assertEquals(['hits' => 1, 'misses' => 1], $stats['geheugen'] ?? null, 'het geheugen telt apart in de cijfers per verzoek');
        $this->assertSame(0, (int) $stats['hits'], 'en niet bij de gekozen opslag');
        Cache::snelWeg('snel_t7');
    }
}
