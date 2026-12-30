<?php

declare(strict_types=1);

/**
 * CronSchedulerTest — de planner van cma/cron.php (Cma\Cron\Scheduler) met echte taakbestanden en echte kindprocessen in een tijdelijke
 * site:
 *  - laden: een goede taak, en elk soort fout bestand apart in loadErrors() zonder dat de rest wegvalt;
 *  - aan de beurt: niet bij de eerste tik, wel daarna; een gemiste run één keer; uit op deze omgeving, aan- en uitzetten in het scherm,
 *    Nu uitvoeren (ook als hij uit staat), onderhoud (de klok tikt, er start niets);
 *  - een run: uitvoer in de daglog met kop- en slotregel, historie, toestand, exitcode, een eigen result(), de maximale looptijd, het slot;
 *  - opruimen: de bewaartermijn, de laatste 10 runs blijven;
 *  - de opdracht voor de Taakplanner.
 *
 *   php cma/tests/TestRunner.php CronSchedulerTest
 */

require_once __DIR__ . '/TestRunner.php';
require_once dirname(__DIR__) . '/autoload.php';

use Cma\Cron\Scheduler;
use Cma\Cron\Task;

class CronSchedulerTest extends TestCase
{
    private string $root = '';

    public function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cma_cron_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/admin/tasks', 0777, true);
        mkdir($this->root . '/scripts', 0777, true);
    }

    public function tearDown(): void
    {
        self::weg($this->root);
    }

    private static function weg(string $pad): void
    {
        if (is_dir($pad)) {
            foreach (array_diff(scandir($pad) ?: [], ['.', '..']) as $f) {
                self::weg($pad . DIRECTORY_SEPARATOR . $f);
            }
            @rmdir($pad);
        } elseif (is_file($pad)) {
            @unlink($pad);
        }
    }

    private function planner(string $omgeving = 'P'): Scheduler
    {
        return new Scheduler($this->root, $this->root . '/src/admin/tasks', $omgeving);
    }

    private function script(string $naam, string $php): string
    {
        file_put_contents($this->root . '/scripts/' . $naam . '.php', "<?php\n" . $php . "\n");
        return 'scripts/' . $naam . '.php';
    }

    /**
     * Een taakbestand met een klasse met een unieke naam (klassen blijven bestaan in het testproces).
     *
     * @param array<string, string> $methodes extra of andere methodes: naam => body
     */
    private function taak(string $key, string $planning, string $script, array $methodes = []): string
    {
        $klasse = 'CronTest' . bin2hex(random_bytes(4)) . 'Task';
        $methodes += [
            'key(): string' => 'return ' . var_export($key, true) . ';',
            'name(): string' => 'return ' . var_export('Taak ' . $key, true) . ';',
            'description(): string' => "return 'Een taak om te testen.';",
            'schedule(): string' => 'return ' . var_export($planning, true) . ';',
            'command(): array' => 'return [' . var_export($script, true) . ", 'een', 'twee'];",
        ];
        $code = "<?php\nfinal class " . $klasse . " extends \\Cma\\Cron\\Task\n{\n";
        foreach ($methodes as $kop => $body) {
            $code .= '    public function ' . $kop . ' { ' . $body . " }\n";
        }
        file_put_contents($this->root . '/src/admin/tasks/' . $klasse . '.php', $code . "}\n");
        return $klasse;
    }

    private static function nu(): DateTimeImmutable
    {
        $t = new DateTimeImmutable();
        return $t->setTime((int) $t->format('G'), (int) $t->format('i'));
    }

    public function testLadenGoedeEnFouteBestanden(): void
    {
        $this->taak('goed', '0 6 * * *', $this->script('ok', 'echo "OK\n";'));
        $this->taak('planning', '0 6 * *', $this->script('ok2', ''));
        $this->taak('script', '0 6 * * *', 'scripts/bestaat_niet.php');
        $this->taak('Hoofdletters', '0 6 * * *', $this->script('ok3', ''));
        $this->taak('goed', '0 7 * * *', $this->script('ok4', ''));
        file_put_contents($this->root . '/src/admin/tasks/GeenTask.php', "<?php\nclass GeenTaakAndereNaam {}\n");
        file_put_contents($this->root . '/src/admin/tasks/KapotTask.php', "<?php\nclass KapotTask extends {\n");
        // Het script van een taak in dezelfde map: niet laden, want dat voert het uit
        $vlag = $this->root . '/script_gestart.txt';
        file_put_contents($this->root . '/src/admin/tasks/task_iets.php', '<?php file_put_contents(' . var_export($vlag, true) . ', "gestart");');

        $p = $this->planner();
        $this->assertEquals(['goed'], array_keys($p->tasks()));
        $fouten = implode("\n", $p->loadErrors());
        $this->assertCount(6, $p->loadErrors(), $fouten);
        $this->assertStringContainsString('vijf velden', $fouten);
        $this->assertStringContainsString('bestaat_niet.php bestaat niet', $fouten);
        $this->assertStringContainsString('kleine letters', $fouten);
        $this->assertStringContainsString('al in gebruik', $fouten);
        $this->assertStringContainsString('GeenTask.php: het bestand bevat geen klasse GeenTask', $fouten);
        $this->assertStringContainsString('KapotTask.php', $fouten);
        $this->assertFalse(is_file($vlag), 'een script naast de taken is niet geladen');
    }

    public function testEenLegeOfOntbrekendeMapIsGeenFout(): void
    {
        $p = new Scheduler($this->root, $this->root . '/bestaat_niet', 'P');
        $this->assertEquals([], $p->tasks());
        $this->assertEquals([], $p->loadErrors());
        $this->assertEquals([], $p->tick());
    }

    public function testEersteTikPlantAlleenDaarnaLooptHij(): void
    {
        $this->taak('elke', '* * * * *', $this->script('elke', 'echo "OK\nargumenten: " . implode(",", array_slice($argv, 1)) . "\n";'));
        $p = $this->planner();
        $nu = self::nu();

        $this->assertEquals([], $p->tick($nu), 'de eerste tik ziet de taak alleen');
        $runs = $p->tick($nu->modify('+1 minute'));
        $this->assertCount(1, $runs);
        $this->assertEquals(Task::OK, $runs[0]['status']);
        $this->assertEquals('OK', $runs[0]['summary']);
        $this->assertEquals(0, $runs[0]['exit']);
        $this->assertEquals('schedule', $runs[0]['trigger']);

        $log = (string) file_get_contents($p->logPath('elke', date('Y-m-d')));
        $this->assertStringContainsString('start (gepland): scripts/elke.php een twee', $log);
        $this->assertStringContainsString('argumenten: een,twee', $log, 'de argumenten komen los aan, zonder shell');
        $this->assertStringContainsString('klaar: ok, exitcode 0', $log);

        $historie = $p->history('elke');
        $this->assertCount(1, $historie);
        $this->assertEquals('OK', $historie[0]['summary']);
        $s = $p->state('elke');
        $this->assertEquals(Task::OK, $s['last_status']);
        $tik = $nu->modify('+1 minute')->getTimestamp();
        $this->assertTrue($p->clockTicking($tik + Scheduler::CLOCK_STALE_MINUTES * 60));
        $this->assertFalse($p->clockTicking($tik + Scheduler::CLOCK_STALE_MINUTES * 60 + 1));
    }

    public function testGemisteRunsLopenEenKeer(): void
    {
        $this->taak('dag', '0 6 * * *', $this->script('dag', 'echo "OK\n";'));
        $p = $this->planner();
        // De taak werd een week geleden voor het eerst gezien; daarna stond de klok stil
        $p->tick(self::nu()->modify('-7 days'));
        $this->assertCount(1, $p->tick(self::nu()), 'de laatste gemiste run loopt');
        $this->assertEquals([], $p->tick(self::nu()->modify('+1 minute')), 'en daarna niet nog eens voor elke gemiste dag');
    }

    public function testUitOpDezeOmgevingAanzettenEnNuUitvoeren(): void
    {
        $this->taak('prod', '* * * * *', $this->script('prod', 'echo "OK\n";'), [
            'enabledOn(string $environment): bool' => "return \$environment === 'P';",
        ]);
        $p = $this->planner('T');
        $taak = $p->task('prod');
        $nu = self::nu();
        $this->assertFalse($p->isEnabled($taak));
        $p->tick($nu->modify('-10 minutes'));
        $this->assertEquals([], $p->tick($nu->modify('-9 minutes')), 'uit op test');
        $this->assertNull($p->nextRun($taak, $nu));

        $p->setEnabled($taak, true, 'beheerder@example.org');
        $this->assertTrue($p->isEnabled($taak));
        $this->assertTrue($p->isOverridden($taak));
        $this->assertEquals([], $p->tick($nu), 'aanzetten haalt de runs van toen hij uit stond niet in');
        $this->assertCount(1, $p->tick($nu->modify('+1 minute')));

        $p->setEnabled($taak, false, 'beheerder@example.org');
        $this->assertFalse($p->isEnabled($taak));
        $this->assertFalse($p->isOverridden($taak), 'terug naar de stand van de taak voor deze omgeving');

        $p->requestRun($taak, 'beheerder@example.org');
        $runs = $p->tick($nu->modify('+2 minutes'));
        $this->assertCount(1, $runs, 'Nu uitvoeren draait ook een taak die uit staat');
        $this->assertEquals('request', $runs[0]['trigger']);
        $this->assertEquals('beheerder@example.org', $runs[0]['by']);
        $this->assertFalse(array_key_exists('request', $p->state('prod')), 'het verzoek is daarna weg');
        $this->assertEquals([], $p->tick($nu->modify('+3 minutes')));
    }

    public function testPlanningLooptijdEnBewaartermijnPerServerWijzigen(): void
    {
        $this->taak('dag', '0 6 * * *', $this->script('dag', 'echo "OK\n";'));
        $p = $this->planner();
        $taak = $p->task('dag');
        $p->tick(self::nu()->modify('-7 days'));   // een week geleden gezien; daarna stond de klok stil

        $fouten = $p->saveSettings($taak, '0 6 * *', 0, 0, 'beheerder@example.org');
        $this->assertEquals(['schedule', 'max_runtime', 'log_retention_days'], array_keys($fouten), 'elk fout veld een eigen melding');
        $this->assertStringContainsString('vijf velden', $fouten['schedule']);
        $this->assertFalse($p->isChanged($taak), 'een fout bewaart niets');

        $this->assertEquals([], $p->saveSettings($taak, '  30   5 * * * ', 60, 7, 'beheerder@example.org'));
        $this->assertEquals('30 5 * * *', $p->schedule($taak), 'spaties rechtgezet');
        $this->assertEquals(60, $p->maxRuntime($taak));
        $this->assertEquals(7, $p->logRetentionDays($taak));
        $this->assertTrue($p->isChanged($taak));
        $this->assertEquals('beheerder@example.org', $p->state('dag')['changed_by']);
        $this->assertEquals('05:30', $p->nextRun($taak, self::nu())->format('H:i'));
        $this->assertEquals('0 6 * * *', $taak->schedule(), 'de taak zelf blijft de standaard');
        $this->assertEquals([], $p->tick(self::nu()), 'een nieuwe planning haalt geen gemiste run in');

        // Alleen wat afwijkt wordt bewaard; de standaard weer invullen haalt de wijziging weg
        $this->assertEquals([], $p->saveSettings($taak, '30 5 * * *', 3600, 30, 'beheerder@example.org'));
        $this->assertEquals(['schedule'], array_values(array_intersect(['schedule', 'max_runtime', 'log_retention_days'], array_keys($p->state('dag')))));
        $this->assertEquals([], $p->saveSettings($taak, '0 6 * * *', 3600, 30, 'beheerder@example.org'));
        $this->assertFalse($p->isChanged($taak));
        $this->assertEquals('0 6 * * *', $p->schedule($taak));

        // De gewijzigde looptijd geldt bij het draaien
        $this->taak('traag', '* * * * *', $this->script('traag', 'sleep(10); echo "OK\n";'));
        $p = $this->planner();   // de lijst met taken is per planner geladen
        $traag = $p->task('traag');
        $p->saveSettings($traag, '* * * * *', 1, 30, 'beheerder@example.org');
        $begin = time();
        $run = $p->run($traag, 'cli');
        $this->assertTrue(time() - $begin < 8, 'het proces is gestopt');
        $this->assertStringContainsString('Gestopt na 1 s', $run['summary']);
    }

    public function testOnderhoudTiktMaarStartNiets(): void
    {
        $this->taak('elke', '* * * * *', $this->script('elke', 'echo "OK\n";'));
        $p = $this->planner();
        $nu = self::nu();
        $p->tick($nu);
        file_put_contents($this->root . '/maintenance.flag', 'deploy');
        $this->assertEquals([], $p->tick($nu->modify('+1 minute')));
        $this->assertTrue($p->clock()['maintenance']);
        unlink($this->root . '/maintenance.flag');
        $this->assertCount(1, $p->tick($nu->modify('+2 minutes')), 'na het onderhoud loopt hij weer');
    }

    public function testExitcodeEnEigenUitkomst(): void
    {
        $this->taak('fout', '* * * * *', $this->script('fout', 'echo "Mis\n"; fwrite(STDERR, "details\n"); exit(3);'));
        $this->taak('eigen', '* * * * *', $this->script('eigen', 'echo "ERROR\n2 fouten, zie het rapport\n";'), [
            'result(int $exitCode, string $output): array' => "\$r = self::lines(\$output); return ['status' => (\$r[0] ?? '') === 'ERROR' ? self::WARNING : self::OK, 'summary' => \$r[1] ?? ''];",
        ]);
        $p = $this->planner();
        $fout = $p->run($p->task('fout'), 'cli');
        $this->assertEquals(Task::ERROR, $fout['status']);
        $this->assertEquals(3, $fout['exit']);
        $this->assertEquals('Mis', $fout['summary']);
        $this->assertStringContainsString('details', (string) file_get_contents($p->logPath('fout', date('Y-m-d'))), 'ook de foutuitvoer staat in de log');

        $eigen = $p->run($p->task('eigen'), 'cli');
        $this->assertEquals(Task::WARNING, $eigen['status']);
        $this->assertEquals('2 fouten, zie het rapport', $eigen['summary']);
    }

    /** Een taak die een webpagina schrijft: de samenvatting is de tekst van de body, niet "<html><head>". */
    public function testWebpaginaAlsUitvoer(): void
    {
        $kop = '<HTML><HEAD>	<STYLE>body{font-size:10px}</STYLE></HEAD><BODY>';
        $this->taak('pagina', '* * * * *', $this->script('pagina', 'echo ' . var_export($kop . '<h1>Test is UIT</h1><script>var x = 1;</script>'
            . '<div>Herinnering:&nbsp;<b>3 bericht(en)</b></div><hr>Klaar!<fieldset><legend>Mailrem</legend>Verstuurd: 3 adres(sen)</fieldset></BODY></HTML>', true) . ';'));
        $this->taak('lang', '* * * * *', $this->script('lang', 'echo ' . var_export($kop . '<h1>Begin</h1>', true)
            . ', str_repeat("<div>SELECT * FROM t WHERE a &lt; 4</div>", 200), "<hr>Klaar!</BODY></HTML>";'));
        $this->taak('stuk', '* * * * *', $this->script('stuk', 'echo "<html><head><style>body{"; fwrite(STDERR, "Fatal error: mis\n"); exit(255);'));
        $this->taak('leeg', '* * * * *', $this->script('leeg', 'echo "<html><head><title>x</title></head><body></body></html>";'));
        $this->taak('tekst', '* * * * *', $this->script('tekst', 'echo "2 regels met <html> erin\ntweede\n";'));
        $p = $this->planner();
        $s = static fn(string $key): string => (string) $p->run($p->task($key), 'cli')['summary'];
        $this->assertEquals('Test is UIT · Herinnering: 3 bericht(en) · Klaar! · Mailrem: Verstuurd: 3 adres(sen)', $s('pagina'));
        $lang = $s('lang');
        $this->assertTrue(str_starts_with($lang, 'Begin · SELECT * FROM t WHERE a < 4') && str_contains($lang, ' … ') && str_ends_with($lang, 'Klaar!'), $lang);
        $this->assertTrue(mb_strlen($lang) <= Task::SUMMARY_MAX, 'niet langer dan het maximum');
        $this->assertStringContainsString('Fatal error: mis', $s('stuk'), 'gestopt in de head: de foutuitvoer blijft zichtbaar');
        $this->assertEquals('Klaar, zonder uitvoer', $s('leeg'));
        $this->assertEquals('2 regels met <html> erin', $s('tekst'), 'gewone tekst blijft de eerste regel');
    }

    public function testMaximaleLooptijd(): void
    {
        $this->taak('traag', '* * * * *', $this->script('traag', 'sleep(10); echo "OK\n";'), ['maxRuntime(): int' => 'return 1;']);
        $p = $this->planner();
        $begin = time();
        $run = $p->run($p->task('traag'), 'cli');
        $this->assertTrue(time() - $begin < 8, 'het proces is gestopt');
        $this->assertEquals(Task::ERROR, $run['status']);
        $this->assertStringContainsString('Gestopt na 1 s', $run['summary']);
    }

    public function testEenTaakDieNogLooptSlaatOver(): void
    {
        $this->taak('slot', '* * * * *', $this->script('slot', 'echo "OK\n";'));
        $p = $this->planner();
        @mkdir($this->root . '/.cache/cron', 0777, true);
        $h = fopen($this->root . '/.cache/cron/slot.run.lock', 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));
        try {
            $this->assertTrue($p->isRunning('slot'));
            $run = $p->run($p->task('slot'), 'cli');
            $this->assertEquals('busy', $run['status']);
            $this->assertEquals([], $p->history('slot'));
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        $this->assertFalse($p->isRunning('slot'));
        $this->assertEquals(Task::OK, $p->run($p->task('slot'), 'cli')['status']);
    }

    public function testOpruimenNaDeBewaartermijn(): void
    {
        $this->taak('oud', '0 6 * * *', $this->script('oud', 'echo "OK\n";'), ['logRetentionDays(): int' => 'return 5;']);
        $p = $this->planner();
        $taak = $p->task('oud');
        $dir = $p->logDir('oud');
        mkdir($dir, 0777, true);
        $nu = time();
        $regels = '';
        // 14 runs, één per dag van 20 tot 7 dagen geleden: allemaal ouder dan 5 dagen
        for ($d = 20; $d >= 7; $d--) {
            $start = $nu - $d * 86400;
            $regels .= json_encode(['start' => $start, 'end' => $start + 1, 'status' => 'ok', 'summary' => 'dag ' . $d]) . "\n";
            file_put_contents($p->logPath('oud', date('Y-m-d', $start)), "log\n");
        }
        file_put_contents($dir . '/history.jsonl', $regels);
        file_put_contents($p->logPath('oud', date('Y-m-d', $nu - 30 * 86400)), "zonder run\n");

        $p->cleanup($taak, $nu);
        $historie = $p->history('oud', 100);
        $this->assertCount(Scheduler::KEEP_RUNS, $historie, 'de laatste runs blijven, ook buiten de termijn');
        $this->assertEquals('dag 7', $historie[0]['summary']);
        $this->assertCount(Scheduler::KEEP_RUNS, $p->logDates('oud'), 'alleen de logs van de bewaarde runs');
        $this->assertFalse(is_file($p->logPath('oud', date('Y-m-d', $nu - 30 * 86400))));
        $this->assertFalse(is_file($p->logPath('oud', date('Y-m-d', $nu - 20 * 86400))));
    }

    public function testOpdrachtVoorDeTaakplanner(): void
    {
        $p = $this->planner();
        $win = $p->registerCommand('Windows');
        $this->assertStringContainsString('-MultipleInstances Parallel', $win, 'een lange taak houdt de volgende tik niet tegen');
        $this->assertStringContainsString('-RepetitionInterval (New-TimeSpan -Minutes 1)', $win);
        $this->assertStringContainsString(str_replace('/', '\\', $this->root) . '\\cma\\cron.php', $win);
        $this->assertStringContainsString("-TaskName 'CMA cron " . basename($this->root) . "'", $win);
        $this->assertTrue(str_starts_with($p->registerCommand('Linux'), '* * * * * '), 'een regel voor crontab');
    }
}
