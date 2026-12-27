<?php
/**
 * LogreaderBronnenTest — de keuzelijst toont alleen logs die er zijn.
 *
 * Run with: php cma/tests/TestRunner.php LogreaderBronnenTest
 *
 * Waarom deze test bestaat:
 * De logreader bood elke bekende logbron aan, ook die op deze site nooit
 * aangemaakt wordt. "Ongeautoriseerde toegang" verschijnt pas als de RBAC-poort
 * iemand tegenhoudt, en de cache-log pas als er iets gecachet is — op een site
 * waar dat niet gebeurt kiest de beheerder dus iets dat gegarandeerd "Log
 * bestand niet gevonden" oplevert. Dat leest als kapot, terwijl er niets aan de
 * hand is.
 *
 * Twee dingen die daarbij niet mogen sneuvelen: de gekozen bron blijft in de
 * lijst staan (anders wijst de keuzelijst iets anders aan dan wat eronder
 * getoond wordt), en een bron met datumrotatie telt als aanwezig zodra er één
 * bestand van bestaat — niet alleen dat van de gekozen datum.
 */

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/../tools/logreader_bronnen.inc';

class LogreaderBronnenTest extends TestCase
{
    private string $tmp;

    public function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/logreader-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0755, true);
    }

    public function tearDown(): void
    {
        foreach ((glob($this->tmp . '/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->tmp);
    }

    private function bestand(string $naam): string
    {
        $pad = $this->tmp . '/' . $naam;
        file_put_contents($pad, '');
        return $pad;
    }

    public function testEenBestandDatErNietIsVerdwijntUitDeLijst(): void
    {
        $bronnen = [
            'cache'        => ['name' => 'Cache Log', 'path' => $this->bestand('cache.log')],
            'unauthorized' => ['name' => 'Ongeautoriseerde toegang', 'path' => $this->tmp . '/bestaat-niet.log'],
        ];

        $over = cma_logreader_beschikbare_bronnen($bronnen, 'cache', []);
        $this->assertEquals(['cache'], array_keys($over));
    }

    public function testEenLeegBestandTeltAlsAanwezig(): void
    {
        // Het bestand bestaat, dus het systeem heeft het aangemaakt. Leeg is een
        // uitkomst, geen reden om de keuze te verbergen.
        $bronnen = ['cache' => ['name' => 'Cache Log', 'path' => $this->bestand('cache.log')]];
        $this->assertEquals(['cache'], array_keys(cma_logreader_beschikbare_bronnen($bronnen, 'perf', [])));
    }

    public function testDeGekozenBronBlijftAltijdStaan(): void
    {
        // Anders zou de keuzelijst een andere bron aanwijzen dan wat eronder staat
        // — bijvoorbeeld vlak nadat je het log geleegd én verwijderd hebt.
        $bronnen = ['unauthorized' => ['name' => 'Ongeautoriseerde toegang', 'path' => $this->tmp . '/weg.log']];
        $this->assertEquals(['unauthorized'],
            array_keys(cma_logreader_beschikbare_bronnen($bronnen, 'unauthorized', [])));
    }

    public function testDatumgeroteerdeBronTeltZodraErEenDatumIs(): void
    {
        // path wijst naar de gekozen datum; de bron hoort te blijven staan zolang
        // er van welke datum dan ook een bestand is.
        $bronnen = [
            'perf'  => ['name' => 'Performance Log', 'path' => $this->tmp . '/perf_2026-08-14.log'],
            'debug' => ['name' => 'Debug Log',       'path' => $this->tmp . '/debug_2026-08-14.log'],
        ];

        $over = cma_logreader_beschikbare_bronnen($bronnen, 'perf', [
            'perf'  => ['2026-08-01'],
            'debug' => [],
        ]);
        $this->assertEquals(['perf'], array_keys($over));
    }

    public function testVolgordeBlijftZoalsGedefinieerd(): void
    {
        $bronnen = [
            'perf'   => ['name' => 'Performance Log', 'path' => $this->bestand('perf.log')],
            'cache'  => ['name' => 'Cache Log',       'path' => $this->tmp . '/weg.log'],
            'deploy' => ['name' => 'Deploy Log',      'path' => $this->bestand('deploy.log')],
        ];

        $this->assertEquals(['perf', 'deploy'],
            array_keys(cma_logreader_beschikbare_bronnen($bronnen, 'perf', [])));
    }

    public function testEenPadDatLeegIsTeltNietMee(): void
    {
        // ini_get('error_log') levert een lege string op als er geen PHP-log is
        // ingesteld; is_file('') zou dat anders als "niet gevonden" doorlaten.
        $bronnen = ['php' => ['name' => 'PHP Error Log', 'path' => '']];
        $this->assertEquals([], array_keys(cma_logreader_beschikbare_bronnen($bronnen, 'perf', [])));
    }

    /** Een logmap met twee dagen per soort, een app-log en een PHP-log per dag. */
    private function logmap(): string
    {
        foreach (['perf', 'debug', '404', 'cache', 'app', 'phperrors'] as $map) {
            mkdir($this->tmp . '/' . $map);
        }
        foreach (['perf/perf_2026-12-01.log', 'perf/perf_2026-12-02.log', 'debug/debug_2026-12-01.log', '404/404_2026-12-01.log', '404/404_2026-12-02.log',
            'perf/perf_notities.log', 'cache/cache.log', 'app/app_2026-12-01.log', 'phperrors/php_errors_2026-12-01.log', 'phperrors/php_errors_2026-12-02.log'] as $f) {
            file_put_contents($this->tmp . '/' . $f, "regel\n");
        }
        return $this->tmp;
    }

    private function logmapWeg(): void
    {
        foreach ((glob($this->tmp . '/*/*') ?: []) as $f) { @unlink($f); }
        foreach ((glob($this->tmp . '/*', GLOB_ONLYDIR) ?: []) as $d) { @rmdir($d); }
    }

    public function testAllesLeegmakenPaktAlleDagenVanAlleenDieSoort(): void
    {
        $map = $this->logmap();
        $uit = cma_logreader_leegmaken(cma_logreader_bestanden('404', $map));
        $this->assertEquals(['gelukt' => 2, 'mislukt' => []], $uit);
        $this->assertEquals([], glob($map . '/404/*'), 'alle dagen van 404 weg');
        $this->assertEquals(2, count(cma_logreader_bestanden('perf', $map)), 'een andere soort blijft staan, een bestand zonder datum telt niet mee');
        $this->logmapWeg();
    }

    public function testEenDagLeegmakenLaatDeAndereDagenStaan(): void
    {
        $map = $this->logmap();
        cma_logreader_leegmaken(cma_logreader_bestanden('perf', $map, '', '2026-12-01'));
        $this->assertFalse(is_file($map . '/perf/perf_2026-12-01.log'));
        $this->assertTrue(is_file($map . '/perf/perf_2026-12-02.log'));
        $this->assertEquals([], cma_logreader_bestanden('debug', $map, '', '2026-12-02'), 'een dag zonder log');
        $this->logmapWeg();
    }

    public function testEenVastLogbestandBlijftLeegStaan(): void
    {
        $map = $this->logmap();
        cma_logreader_leegmaken(cma_logreader_bestanden('cache', $map));
        $this->assertEquals('', file_get_contents($map . '/cache/cache.log'));
        $this->assertEquals([], cma_logreader_bestanden('deploy', $map), 'geen deploy-log: niets te doen');
        $this->logmapWeg();
    }

    public function testDeLogsVanEenGeplandeTaakPerDag(): void
    {
        // cma/cron.php schrijft per taak cron/<sleutel>/<sleutel>_<datum>.log (Cma\Cron\Scheduler::logPath())
        foreach (['stb_sync', 'ander'] as $taak) {
            mkdir($this->tmp . '/cron/' . $taak, 0755, true);
            foreach (['2026-12-01', '2026-12-02'] as $dag) {
                file_put_contents($this->tmp . '/cron/' . $taak . '/' . $taak . '_' . $dag . '.log', "regel\n");
            }
        }
        file_put_contents($this->tmp . '/cron/stb_sync/history.jsonl', "{}\n");
        try {
            $this->assertTrue(cma_logreader_per_dag('taak_stb_sync'));
            $this->assertTrue(cma_logreader_per_dag('perf'));
            $this->assertFalse(cma_logreader_per_dag('cache'));
            $this->assertEquals('stb_sync', cma_logreader_taak('taak_stb_sync'));
            $this->assertNull(cma_logreader_taak('taak_../perf'), 'de sleutel wordt een pad: alleen kleine letters, cijfers en _');
            $this->assertEquals([], cma_logreader_bestanden('taak_../cron', $this->tmp));

            $this->assertEquals(2, count(cma_logreader_bestanden('taak_stb_sync', $this->tmp)), 'de historie is geen log');
            cma_logreader_leegmaken(cma_logreader_bestanden('taak_stb_sync', $this->tmp, '', '2026-12-01'));
            $this->assertFalse(is_file($this->tmp . '/cron/stb_sync/stb_sync_2026-12-01.log'));
            $this->assertTrue(is_file($this->tmp . '/cron/stb_sync/stb_sync_2026-12-02.log'));
            $this->assertTrue(is_file($this->tmp . '/cron/ander/ander_2026-12-01.log'), 'een andere taak blijft staan');
            $this->assertTrue(is_file($this->tmp . '/cron/stb_sync/history.jsonl'));
        } finally {
            foreach ((glob($this->tmp . '/cron/*/*') ?: []) as $f) { @unlink($f); }
            foreach ((glob($this->tmp . '/cron/*', GLOB_ONLYDIR) ?: []) as $d) { @rmdir($d); }
            @rmdir($this->tmp . '/cron');
        }
    }

    public function testBijDePhpLogHorenAlleDagenEnHetIngesteldeBestandEenKeer(): void
    {
        $map = $this->logmap();
        $this->assertEquals(2, count(cma_logreader_bestanden('php', $map, $map . '/phperrors/php_errors_2026-12-02.log')));
        $this->assertEquals([], cma_logreader_bestanden('php', $map, ''), 'geen PHP-log ingesteld');
        $this->logmapWeg();
    }
}
