<?php
/**
 * De klok van de geplande taken: de Windows Taakplanner (of cron) start dit elke minuut, alleen via de opdrachtregel.
 *
 * Elke tik draait de taken die aan de beurt zijn (Cma\Cron\Scheduler), elk in een eigen proces. De taken staan in de map van de
 * instelling cron_tasks_dir (standaard src/admin/tasks), elk als eigen klasse (Cma\Cron\Task). Het scherm is Geplande taken in de CMA;
 * de opdracht om dit in de Taakplanner te zetten staat daar en in de CMA-documentatie, onderwerp Geplande taken.
 *
 *   php cma/cron.php                 één tik: draai wat aan de beurt is
 *   php cma/cron.php --taak=<sleutel>  draai die taak nu, ook als hij uit staat of niet gepland is
 *   php cma/cron.php --lijst         toon de taken met hun planning en laatste uitkomst
 *
 * Exitcodes: 0 = in orde, 1 = een taak eindigde met een fout of een taak is niet te laden, 2 = verkeerd aangeroepen.
 * Via de webserver bestaat dit script niet (404): het kent geen inlog en start processen.
 */

declare(strict_types=1);

use Cma\Cron\Scheduler;
use Cma\Cron\Task;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// De onderhoudspagina van _bootstrap.php laat /cma/ door; tijdens onderhoud tikt de klok wel, maar start de planner niets
$_SERVER['REQUEST_URI'] ??= '/cma/cron.php';

// Een bootstrap die halverwege afbreekt eindigt met exit 0; dat zou de Taakplanner als "gelukt" lezen
$gebootstrapt = false;
register_shutdown_function(static function () use (&$gebootstrapt): void {
    if (!$gebootstrapt) {
        fwrite(STDERR, "FOUT: bootstrap.inc brak af voordat de planner begon; er is niets gestart.\n");
        exit(1);
    }
});

require_once __DIR__ . '/bootstrap.inc';
$gebootstrapt = true;
@set_time_limit(0);

$args = array_slice($argv, 1);
$taakSleutel = null;
$lijst = false;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--taak=')) {
        $taakSleutel = substr($arg, 7);
    } elseif ($arg === '--lijst') {
        $lijst = true;
    } else {
        fwrite(STDERR, 'Onbekende optie: ' . $arg . "\nGebruik: php cma/cron.php [--taak=<sleutel>] [--lijst]\n");
        exit(2);
    }
}

$planner = Scheduler::forSite();
$taken = $planner->tasks();
foreach ($planner->loadErrors() as $fout) {
    fwrite(STDERR, 'FOUT in ' . $planner->tasksDir() . ': ' . $fout . "\n");
    error_log('[cron] ' . $fout);
}
$exit = $planner->loadErrors() === [] ? 0 : 1;

if ($lijst) {
    $nu = new DateTimeImmutable();
    if ($taken === []) {
        echo 'Geen taken in ' . $planner->tasksDir() . ".\n";
    }
    foreach ($taken as $taak) {
        $s = $planner->state($taak->key());
        $volgende = $planner->nextRun($taak, $nu);
        echo $taak->key() . ' (' . $taak->name() . '): ' . $planner->schedule($taak) . ', ' . ($planner->isEnabled($taak) ? 'aan' : 'uit')
            . ', volgende ' . ($volgende ? $volgende->format('Y-m-d H:i') : '-')
            . (isset($s['last_start']) ? ', laatste ' . date('Y-m-d H:i', (int) $s['last_start']) . ' ' . ($s['last_status'] ?? '?') . ': ' . ($s['last_summary'] ?? '') : '') . "\n";
    }
    exit($exit);
}

if ($taakSleutel !== null) {
    $taak = $planner->task($taakSleutel);
    if ($taak === null) {
        fwrite(STDERR, 'Onbekende taak: ' . $taakSleutel . ' (bekend: ' . (implode(', ', array_keys($taken)) ?: 'geen') . ")\n");
        exit(2);
    }
    $run = $planner->run($taak, 'cli', '', static function (string $chunk): void {
        echo $chunk;
    });
    echo "\n" . $taak->key() . ': ' . $run['status'] . ' - ' . $run['summary'] . "\n";
    exit($run['status'] === Task::ERROR || $run['status'] === 'busy' ? 1 : $exit);
}

foreach ($planner->tick() as $run) {
    echo $run['key'] . ': ' . $run['status'] . (isset($run['duration']) ? ' (' . $run['duration'] . ' s)' : '') . ' - ' . $run['summary'] . "\n";
    if ($run['status'] === Task::ERROR) {
        $exit = 1;
    }
}
exit($exit);
