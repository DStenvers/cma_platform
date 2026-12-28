<?php
/**
 * De planner achter cma/cron.php en het scherm Geplande taken.
 *
 * De klok is de Windows Taakplanner (of cron op Linux): die start cma/cron.php elke minuut. Elke tik kijkt welke taken aan de beurt zijn
 * en draait ze na elkaar, elk in een eigen PHP-proces met een eigen slot en een maximale looptijd. Een taak die nog loopt, slaat de
 * volgende tik over; omdat de Taakplanner elke minuut een nieuwe tik start (ook als de vorige nog bezig is), houdt een lange taak de
 * andere niet op. Een fout in één taak stopt de rest niet.
 *
 * Aan de beurt: het laatste geplande moment ligt na de laatste start (en na het moment dat de taak voor het eerst gezien, weer aangezet of
 * van planning veranderd is). Een gemiste run (de klok stond stil) loopt dus één keer bij de volgende tik, niet voor elke gemiste keer. Een
 * verzoek uit het scherm (Nu uitvoeren) loopt bij de volgende tik. Tijdens onderhoud (maintenance.flag) tikt de klok wel, maar start er niets.
 *
 * Planning, maximale looptijd en bewaartermijn staan in de taak; het scherm kan ze per server wijzigen. Lees ze daarom
 * altijd via schedule(), maxRuntime() en logRetentionDays() van de planner, niet van de taak.
 *
 * Bestanden, per site:
 *   .cache/cron/<key>.json        toestand: aan/uit, gewijzigde instellingen, verzoek, laatste run (+ .json.lock)
 *   .cache/cron/<key>.run.lock    slot zolang de taak draait
 *   .cache/cron/clock.json        de laatste tik van de klok
 *   .logs/cron/<key>/<key>_<datum>.log  alle uitvoer van die dag, per run een kop- en slotregel (Logbestanden lezen: Taak: <naam>)
 *   .logs/cron/<key>/history.jsonl      per run één regel: start, einde, duur, status, samenvatting, exitcode, aanleiding
 */

declare(strict_types=1);

namespace Cma\Cron;

use App\Library\Application;
use App\Library\DatabaseRelease;
use App\Library\GedeeldBestand;
use App\Library\Settings;
use Cma\Services\ProcessRunner;

final class Scheduler
{
    /** De laatste zo veel runs blijven altijd in de historie, ook als ze ouder zijn dan de bewaartermijn. */
    public const KEEP_RUNS = 10;

    /** Na zo veel minuten zonder tik tikt de klok niet meer. */
    public const CLOCK_STALE_MINUTES = 5;

    /** Een samenvatting is één regel in het scherm. */
    private const SUMMARY_MAX = 300;

    /** @var array<string, Task>|null */
    private ?array $tasks = null;

    /** @var list<string> */
    private array $loadErrors = [];

    public function __construct(private readonly string $root, private readonly string $tasksDir, private readonly string $environment)
    {
    }

    /** De planner van deze site: de map uit de instelling cron_tasks_dir, de omgeving uit Application omgeving. */
    public static function forSite(): self
    {
        $root = DatabaseRelease::root();
        $dir = trim((string) Settings::get('cron_tasks_dir'));
        $absoluut = preg_match('~^([a-zA-Z]:)?[/\\\\]~', $dir) === 1;
        return new self($root, $absoluut ? rtrim($dir, '/\\') : $root . '/' . trim($dir, '/\\'), strtoupper((string) Application::get('omgeving', '')));
    }

    public function root(): string
    {
        return $this->root;
    }

    public function tasksDir(): string
    {
        return $this->tasksDir;
    }

    public function environment(): string
    {
        return $this->environment;
    }

    /**
     * De taken van de site, op sleutel en gesorteerd op naam. Elk bestand <Naam>Task.php in de map bevat de klasse <Naam>Task (zonder namespace), een uitbreiding
     * van Task. Alleen die bestanden: de scripts van de taken staan in dezelfde map, en een script laden zou het uitvoeren. Een bestand
     * dat geen goede taak beschrijft, staat in loadErrors(); de andere taken laden gewoon.
     *
     * @return array<string, Task>
     */
    public function tasks(): array
    {
        if ($this->tasks !== null) {
            return $this->tasks;
        }
        $this->tasks = [];
        $this->loadErrors = [];
        foreach (glob($this->tasksDir . '/*Task.php') ?: [] as $file) {
            $class = basename($file, '.php');
            try {
                require_once $file;
                if (!class_exists($class, false) || !is_subclass_of($class, Task::class)) {
                    throw new \RuntimeException('het bestand bevat geen klasse ' . $class . ' die Cma\\Cron\\Task uitbreidt');
                }
                $task = new $class();
                $this->validate($task);
                if (isset($this->tasks[$task->key()])) {
                    throw new \RuntimeException('de sleutel ' . $task->key() . ' is al in gebruik');
                }
                $this->tasks[$task->key()] = $task;
            } catch (\Throwable $e) {
                $this->loadErrors[] = basename($file) . ': ' . $e->getMessage();
            }
        }
        uasort($this->tasks, static fn(Task $a, Task $b): int => strcasecmp($a->name(), $b->name()));
        return $this->tasks;
    }

    /** @return list<string> */
    public function loadErrors(): array
    {
        $this->tasks();
        return $this->loadErrors;
    }

    public function task(string $key): ?Task
    {
        return $this->tasks()[$key] ?? null;
    }

    private function validate(Task $task): void
    {
        if (preg_match('/^[a-z0-9_]+$/', $task->key()) !== 1) {
            throw new \RuntimeException('de sleutel "' . $task->key() . '" mag alleen kleine letters, cijfers en _ bevatten');
        }
        if (trim($task->name()) === '') {
            throw new \RuntimeException('de taak heeft geen naam');
        }
        new CronExpression($task->schedule());
        $command = $task->command();
        if ($command === [] || !is_string($command[0] ?? null) || !is_file($this->root . '/' . ltrim($command[0], '/\\'))) {
            throw new \RuntimeException('het script ' . (string) ($command[0] ?? '(leeg)') . ' bestaat niet in ' . $this->root);
        }
        if ($task->maxRuntime() < 1 || $task->logRetentionDays() < 1) {
            throw new \RuntimeException('maximale looptijd en bewaartermijn moeten minstens 1 zijn');
        }
    }

    // ---- Toestand ----

    private function stateDir(): string
    {
        return $this->root . '/.cache/cron';
    }

    private function statePath(string $key): string
    {
        return $this->stateDir() . '/' . $key . '.json';
    }

    /** @return array<string, mixed> */
    public function state(string $key): array
    {
        $lock = @fopen($this->statePath($key) . '.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_SH);
        }
        try {
            $raw = @file_get_contents($this->statePath($key));
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        $state = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($state) ? $state : [];
    }

    /**
     * Lezen, aanpassen en wegschrijven onder een slot: cron.php en het scherm schrijven allebei in deze toestand.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function updateState(string $key, callable $change): array
    {
        self::ensureDir($this->stateDir());
        $lock = @fopen($this->statePath($key) . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('De toestand van taak ' . $key . ' is niet te schrijven: ' . $this->statePath($key) . '.lock (schrijfrecht?).');
        }
        try {
            flock($lock, LOCK_EX);
            $raw = @file_get_contents($this->statePath($key));
            $state = is_string($raw) ? json_decode($raw, true) : null;
            $state = $change(is_array($state) ? $state : []);
            if (@file_put_contents($this->statePath($key), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
                throw new \RuntimeException('De toestand van taak ' . $key . ' is niet te schrijven: ' . $this->statePath($key) . ' (schrijfrecht?).');
            }
            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Aan of uit: wat iemand in het scherm koos, anders wat de taak voor deze omgeving zegt. */
    public function isEnabled(Task $task): bool
    {
        $enabled = $this->state($task->key())['enabled'] ?? null;
        return is_bool($enabled) ? $enabled : $task->enabledOn($this->environment);
    }

    /** True als de stand afwijkt van wat de taak voor deze omgeving zegt (in het scherm gezet). */
    public function isOverridden(Task $task): bool
    {
        return is_bool($this->state($task->key())['enabled'] ?? null);
    }

    /**
     * Aan- of uitzetten. Gelijk aan de stand van de taak voor deze omgeving: dan geldt die weer. Aanzetten haalt geen gemiste runs in;
     * uitzetten vergeet een verzoek.
     */
    public function setEnabled(Task $task, bool $on, string $by): void
    {
        $default = $task->enabledOn($this->environment);
        $this->updateState($task->key(), static function (array $s) use ($on, $by, $default): array {
            if ($on === $default) {
                unset($s['enabled']);
            } else {
                $s['enabled'] = $on;
            }
            $s['enabled_by'] = $by;
            $s['enabled_at'] = time();
            if ($on) {
                $s['since'] = time();
            } else {
                unset($s['request']);
            }
            return $s;
        });
    }

    // ---- Instellingen: planning, maximale looptijd, bewaartermijn ----

    /** De planning in cron-notatie: zoals in het scherm gewijzigd, anders die van de taak. */
    public function schedule(Task $task): string
    {
        $s = $this->state($task->key())['schedule'] ?? null;
        return is_string($s) ? $s : $task->schedule();
    }

    /** De maximale looptijd in seconden: zoals in het scherm gewijzigd, anders die van de taak. */
    public function maxRuntime(Task $task): int
    {
        $s = $this->state($task->key())['max_runtime'] ?? null;
        return is_int($s) ? $s : $task->maxRuntime();
    }

    /** De bewaartermijn van logs en historie in dagen: zoals in het scherm gewijzigd, anders die van de taak. */
    public function logRetentionDays(Task $task): int
    {
        $s = $this->state($task->key())['log_retention_days'] ?? null;
        return is_int($s) ? $s : $task->logRetentionDays();
    }

    /** True als planning, looptijd of bewaartermijn in het scherm gewijzigd is. */
    public function isChanged(Task $task): bool
    {
        $s = $this->state($task->key());
        return isset($s['schedule']) || isset($s['max_runtime']) || isset($s['log_retention_days']);
    }

    /**
     * Planning, maximale looptijd (seconden) en bewaartermijn (dagen) bewaren. Een waarde gelijk aan die van de taak wordt niet bewaard:
     * dan geldt de taak weer, ook als die later verandert. Een nieuwe planning telt vanaf nu: een moment dat al voorbij is, loopt niet meer.
     *
     * @return array<string, string> fout per veld (schedule, max_runtime, log_retention_days); leeg = bewaard
     */
    public function saveSettings(Task $task, string $schedule, int $maxRuntime, int $logRetentionDays, string $by): array
    {
        $normaal = static fn(string $planning): string => (string) preg_replace('/\s+/', ' ', trim($planning));
        $schedule = $normaal($schedule);
        $fouten = [];
        try {
            new CronExpression($schedule);
        } catch (\InvalidArgumentException $e) {
            $fouten['schedule'] = $e->getMessage();
        }
        if ($maxRuntime < 1) {
            $fouten['max_runtime'] = 'De maximale looptijd is een heel aantal seconden, minstens 1.';
        }
        if ($logRetentionDays < 1) {
            $fouten['log_retention_days'] = 'De bewaartermijn is een heel aantal dagen, minstens 1.';
        }
        if ($fouten !== []) {
            return $fouten;
        }
        $nieuw = ['schedule' => $schedule, 'max_runtime' => $maxRuntime, 'log_retention_days' => $logRetentionDays];
        $standaard = ['schedule' => $normaal($task->schedule()), 'max_runtime' => $task->maxRuntime(), 'log_retention_days' => $task->logRetentionDays()];
        $oud = $this->schedule($task);
        $this->updateState($task->key(), static function (array $s) use ($nieuw, $standaard, $oud, $by): array {
            foreach ($nieuw as $veld => $waarde) {
                if ($waarde === $standaard[$veld]) {
                    unset($s[$veld]);
                } else {
                    $s[$veld] = $waarde;
                }
            }
            if ($nieuw['schedule'] !== $oud) {
                $s['since'] = time();
            }
            $s['changed_by'] = $by;
            $s['changed_at'] = time();
            return $s;
        });
        return [];
    }

    /** Nu uitvoeren: de volgende tik start de taak. */
    public function requestRun(Task $task, string $by): void
    {
        $this->updateState($task->key(), static function (array $s) use ($by): array {
            $s['request'] = ['at' => time(), 'by' => $by];
            return $s;
        });
    }

    /** Draait de taak nu (houdt een proces zijn slot vast)? */
    public function isRunning(string $key): bool
    {
        $pad = $this->stateDir() . '/' . $key . '.run.lock';
        if (!is_file($pad)) {
            return false;
        }
        $h = @fopen($pad, 'r');
        if ($h === false) {
            return false;
        }
        $vrij = flock($h, LOCK_SH | LOCK_NB);
        if ($vrij) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$vrij;
    }

    /** Waarom deze taak nu moet lopen: 'request' (Nu uitvoeren), 'schedule' (gepland) of null. */
    public function dueReason(Task $task, \DateTimeImmutable $now): ?string
    {
        $s = $this->state($task->key());
        if (!empty($s['request'])) {
            return 'request';
        }
        if (!$this->isEnabled($task) || !isset($s['since'])) {
            return null;
        }
        $previous = (new CronExpression($this->schedule($task)))->previous($now);
        return $previous !== null && $previous->getTimestamp() > max((int) ($s['last_start'] ?? 0), (int) $s['since']) ? 'schedule' : null;
    }

    /** Het volgende geplande moment; null als de taak uit staat of nooit meer loopt. */
    public function nextRun(Task $task, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return $this->isEnabled($task) ? (new CronExpression($this->schedule($task)))->next($now) : null;
    }

    // ---- De klok ----

    private function clockPath(): string
    {
        return $this->stateDir() . '/clock.json';
    }

    /** @return array{time: int, maintenance: bool}|null */
    public function clock(): ?array
    {
        $raw = @file_get_contents($this->clockPath());
        $c = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($c) && isset($c['time']) ? ['time' => (int) $c['time'], 'maintenance' => !empty($c['maintenance'])] : null;
    }

    public function clockTicking(?int $now = null): bool
    {
        $c = $this->clock();
        return $c !== null && ($now ?? time()) - $c['time'] <= self::CLOCK_STALE_MINUTES * 60;
    }

    /**
     * Eén tik: de klok bijwerken en de taken die aan de beurt zijn na elkaar draaien. $out krijgt de uitvoer van de taken mee.
     *
     * @return list<array<string, mixed>> per gestarte (of niet te starten) taak de uitkomst, zoals run()
     */
    public function tick(?\DateTimeImmutable $now = null, ?callable $out = null): array
    {
        $now ??= new \DateTimeImmutable();
        $onderhoud = is_file($this->root . '/' . DatabaseRelease::FLAG);
        self::ensureDir($this->stateDir());
        if (@file_put_contents($this->clockPath(), json_encode(['time' => $now->getTimestamp(), 'maintenance' => $onderhoud])) === false) {
            throw new \RuntimeException('De klok is niet bij te houden: ' . $this->clockPath() . ' is niet te schrijven (schrijfrecht?).');
        }
        if ($onderhoud) {
            return [];
        }
        $runs = [];
        foreach ($this->tasks() as $key => $task) {
            try {
                // Voor het eerst gezien: vanaf nu plannen, niet meteen inhalen
                $state = $this->updateState($key, static fn(array $s): array => $s + ['since' => $now->getTimestamp()]);
                $reason = $this->dueReason($task, $now);
                if ($reason !== null) {
                    $runs[] = $this->run($task, $reason, $reason === 'request' ? (string) ($state['request']['by'] ?? '') : '', $out);
                }
            } catch (\Throwable $e) {
                $melding = 'De planner kon de taak niet starten: ' . $e->getMessage();
                error_log('[cron] ' . $key . ': ' . $melding);
                $runs[] = ['key' => $key, 'status' => Task::ERROR, 'summary' => $melding];
                try {
                    $this->updateState($key, static function (array $s) use ($melding): array {
                        unset($s['request']);
                        return array_merge($s, ['last_status' => Task::ERROR, 'last_summary' => $melding, 'last_end' => time()]);
                    });
                } catch (\Throwable) {
                    // de toestand is niet te schrijven: dat staat al in het PHP-log
                }
            }
        }
        return $runs;
    }

    // ---- Een run ----

    /**
     * Draai de taak nu, in een eigen proces. Loopt hij al, dan status 'busy' en verder niets. $trigger: 'schedule', 'request' of 'cli'.
     *
     * @return array<string, mixed> key, start, end, duration, status, summary, exit, trigger, by
     */
    public function run(Task $task, string $trigger, string $by = '', ?callable $out = null): array
    {
        $key = $task->key();
        self::ensureDir($this->stateDir());
        $lock = @fopen($this->stateDir() . '/' . $key . '.run.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Het slot van taak ' . $key . ' is niet aan te maken in ' . $this->stateDir() . ' (schrijfrecht?).');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['key' => $key, 'status' => 'busy', 'summary' => 'Draait nog'];
        }
        try {
            $start = time();
            $this->updateState($key, static function (array $s) use ($start, $trigger): array {
                unset($s['request']);
                return array_merge($s, ['last_start' => $start, 'last_trigger' => $trigger]);
            });
            $log = $this->logPath($key, date('Y-m-d', $start));
            self::ensureDir(dirname($log));
            $schrijf = static function (string $tekst) use ($log): void {
                @file_put_contents($log, $tekst, FILE_APPEND);
            };
            $command = $task->command();
            $schrijf('==== ' . date('Y-m-d H:i:s', $start) . ' start (' . self::triggerText($trigger, $by) . '): ' . implode(' ', $command) . "\n");

            $exit = -1;
            $stdout = '';
            $stderr = '';
            $mislukt = null;
            $cwd = getcwd();
            @chdir($this->root);
            try {
                $runner = new ProcessRunner($this->stateDir() . '/tmp', $this->maxRuntime($task));
                $r = $runner->runSync($this->commandLine($task), static function (string $chunk) use ($schrijf, $out): void {
                    $schrijf($chunk);
                    if ($out !== null) {
                        $out($chunk);
                    }
                });
                $exit = (int) $r['exitCode'];
                $stdout = (string) $r['output'];
                $stderr = (string) $r['errors'];
            } catch (\Throwable $e) {
                $mislukt = str_contains($e->getMessage(), 'timed out')
                    ? 'Gestopt na ' . $this->maxRuntime($task) . ' s: langer dan de maximale looptijd'
                    : 'Niet gestart: ' . $e->getMessage();
            } finally {
                if ($cwd !== false) {
                    @chdir($cwd);
                }
            }

            if ($mislukt !== null) {
                $result = ['status' => Task::ERROR, 'summary' => $mislukt];
            } else {
                try {
                    $result = $task->result($exit, trim($stdout) !== '' ? $stdout . "\n" . $stderr : $stderr);
                } catch (\Throwable $e) {
                    $result = ['status' => Task::ERROR, 'summary' => 'De uitkomst is niet te bepalen: ' . $e->getMessage()];
                }
                if (!in_array($result['status'] ?? null, [Task::OK, Task::WARNING, Task::ERROR], true)) {
                    $result = ['status' => Task::ERROR, 'summary' => 'Onbekende status "' . (string) ($result['status'] ?? '') . '": ' . (string) ($result['summary'] ?? '')];
                }
            }
            $summary = mb_strimwidth(trim((string) $result['summary']), 0, self::SUMMARY_MAX, '…');
            $end = time();
            $schrijf('==== ' . date('Y-m-d H:i:s', $end) . ' klaar: ' . $result['status'] . ', exitcode ' . $exit . ', ' . ($end - $start) . " s\n");

            $entry = ['start' => $start, 'end' => $end, 'duration' => $end - $start, 'status' => $result['status'], 'summary' => $summary,
                'exit' => $exit, 'trigger' => $trigger, 'by' => $by];
            @file_put_contents($this->historyPath($key), json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
            $state = $this->updateState($key, static fn(array $s): array => array_merge($s, ['last_end' => $end, 'last_status' => $entry['status'],
                'last_summary' => $summary, 'last_duration' => $entry['duration']]));
            if ((int) ($state['cleaned'] ?? 0) < $end - 3600) {
                $this->cleanup($task, $end);
            }
            return ['key' => $key] + $entry;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * php.exe, het script en zijn argumenten als lijst: proc_open start dat zonder shell, dus zonder problemen met aanhalingstekens.
     *
     * @return list<string>
     */
    public function commandLine(Task $task): array
    {
        $command = $task->command();
        $script = $this->root . '/' . ltrim((string) array_shift($command), '/\\');
        return array_merge([ProcessRunner::phpCli(), $script], array_map('strval', $command));
    }

    public static function triggerText(string $trigger, string $by = ''): string
    {
        return match ($trigger) {
            'schedule' => 'gepland',
            'request' => 'Nu uitvoeren' . ($by !== '' ? ', ' . $by : ''),
            'cli' => 'opdrachtregel',
            default => $trigger,
        };
    }

    // ---- Logs en historie ----

    public function logDir(string $key): string
    {
        return $this->root . '/.logs/cron/' . $key;
    }

    public function logPath(string $key, string $date): string
    {
        return $this->logDir($key) . '/' . $key . '_' . $date . '.log';
    }

    private function historyPath(string $key): string
    {
        return $this->logDir($key) . '/history.jsonl';
    }

    /**
     * De runs van een taak, de nieuwste eerst.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $key, int $limit = 100): array
    {
        // GedeeldBestand: een run schrijft tegelijk (LOCK_EX); file() gaf dan op Windows niets, en een lege historie.
        $regels = array_filter(array_map('rtrim', iterator_to_array(GedeeldBestand::regels($this->historyPath($key)), false)), static fn(string $r): bool => $r !== '');
        $runs = [];
        foreach (array_reverse($regels) as $regel) {
            $run = json_decode($regel, true);
            if (is_array($run) && isset($run['start'])) {
                $runs[] = $run;
                if (count($runs) >= $limit) {
                    break;
                }
            }
        }
        return $runs;
    }

    /** Logs en historie ouder dan de bewaartermijn weg; de laatste KEEP_RUNS runs (en hun logs) blijven. */
    public function cleanup(Task $task, ?int $now = null): void
    {
        $now ??= time();
        $key = $task->key();
        $grens = $now - $this->logRetentionDays($task) * 86400;
        $runs = $this->history($key, PHP_INT_MAX);
        $blijft = [];
        foreach ($runs as $i => $run) {
            if ($i < self::KEEP_RUNS || (int) $run['start'] >= $grens) {
                $blijft[] = $run;
            }
        }
        if (count($blijft) < count($runs)) {
            $tekst = implode('', array_map(static fn(array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", array_reverse($blijft)));
            @file_put_contents($this->historyPath($key), $tekst, LOCK_EX);
        }
        $dagen = array_flip(array_map(static fn(array $r): string => date('Y-m-d', (int) $r['start']), $blijft));
        foreach (glob($this->logDir($key) . '/' . $key . '_*.log') ?: [] as $bestand) {
            if (preg_match('/_(\d{4}-\d{2}-\d{2})\.log$/', $bestand, $m) && $m[1] < date('Y-m-d', $grens) && !isset($dagen[$m[1]])) {
                @unlink($bestand);
            }
        }
        $this->updateState($key, static fn(array $s): array => array_merge($s, ['cleaned' => $now]));
    }

    /**
     * De datums met een log van deze taak, de nieuwste eerst (voor Logbestanden lezen).
     *
     * @return list<string>
     */
    public function logDates(string $key): array
    {
        $datums = [];
        foreach (glob($this->logDir($key) . '/' . $key . '_*.log') ?: [] as $bestand) {
            if (preg_match('/_(\d{4}-\d{2}-\d{2})\.log$/', $bestand, $m)) {
                $datums[] = $m[1];
            }
        }
        rsort($datums);
        return $datums;
    }

    // ---- De klok in de Taakplanner zetten ----

    /**
     * De opdracht die cron.php elke minuut laat starten, om één keer op de server te plakken: op Windows PowerShell (als beheerder), met
     * een nieuwe tik elke minuut, ook als de vorige nog loopt; elders een regel voor crontab.
     */
    public function registerCommand(?string $os = null): string
    {
        $php = ProcessRunner::phpCli();
        if (($os ?? PHP_OS_FAMILY) !== 'Windows') {
            return '* * * * * ' . escapeshellarg($php) . ' ' . escapeshellarg($this->root . '/cma/cron.php') . ' > /dev/null 2>&1';
        }
        $ps = static fn(string $s): string => "'" . str_replace("'", "''", str_replace('/', '\\', $s)) . "'";
        $root = str_replace('/', '\\', $this->root);
        return '$a = New-ScheduledTaskAction -Execute ' . $ps($php) . ' -Argument ' . $ps('"' . $root . '\\cma\\cron.php"') . ' -WorkingDirectory ' . $ps($root) . '; '
            . '$t = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1); '
            . '$s = New-ScheduledTaskSettingsSet -MultipleInstances Parallel -StartWhenAvailable -ExecutionTimeLimit ([TimeSpan]::Zero); '
            . 'Register-ScheduledTask -TaskName ' . $ps('CMA cron ' . basename($root)) . ' -Action $a -Trigger $t -Settings $s -User SYSTEM -RunLevel Highest';
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('De map ' . $dir . ' is niet aan te maken (schrijfrecht?).');
        }
    }
}
