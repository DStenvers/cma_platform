<?php
/**
 * Geplande taken — de taken van cma/cron.php (Cma\Cron\Scheduler), zoals de Windows Taakplanner ze toont: per taak de status, de
 * planning in cron-notatie, de volgende en de laatste run met de uitkomst, en de bewaartermijn van de logs; daaronder de historie van de
 * gekozen taak. Nu uitvoeren, Aanzetten en Uitzetten gaan via api/cron.php. Tikt de klok niet, dan staat hier de opdracht om cron.php in de
 * Taakplanner te zetten. Beheerders en hoger; de log van een run (Logbestanden lezen) alleen voor ontwikkelaars.
 */

use App\Library\Date;
use App\Library\Request;
use App\Library\Server;
use Cma\Cron\Scheduler;
use Cma\Cron\Task;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo 'Toegang geweigerd — alleen beheerders.';
    exit;
}

$planner = Scheduler::forSite();
$taken = $planner->tasks();
$nu = new DateTimeImmutable();
$klok = $planner->clock();
$ontwikkelaar = SecurityHelper::isDeveloper();
$gekozen = $taken[(string) Request::query('taak', '')] ?? ($taken === [] ? null : reset($taken));

$h = static fn(string $s): string => Server::htmlEncode($s);
$moment = static fn(?int $ts): string => $ts ? Date::longDate($ts) . ' ' . date('H:i', $ts) : '';
// Midden in een zin: "vandaag", "gisteren" met een kleine letter
$momentInZin = static fn(?int $ts): string => mb_strtolower($moment($ts));
$duur = static function (int $s): string {
    return $s < 60 ? $s . ' s' : intdiv($s, 60) . ' min' . ($s % 60 ? ' ' . ($s % 60) . ' s' : '');
};
$uitkomst = static function (string $status) use ($h): string {
    [$type, $tekst] = match ($status) {
        Task::OK => ['success', 'OK'],
        Task::WARNING => ['warning', 'Waarschuwing'],
        default => ['error', 'Fout'],
    };
    return '<lib-label type="' . $type . '">' . $h($tekst) . '</lib-label>';
};

cma_html_header('Geplande taken');
echo '<body class="contentbody tools tool-cron">';
ToolbarHelper::tool('Geplande taken', $klok ? 'Laatste tik van de klok: ' . $momentInZin($klok['time']) : '');
echo '<div id="c" class="tools">';

if (!$planner->clockTicking()) {
    echo '<lib-message type="warning"><p>' . ($klok === null ? 'De klok tikt niet: cma/cron.php is op deze server nog nooit gestart.'
        : 'De klok tikt niet: cma/cron.php is sinds ' . $h($momentInZin($klok['time'])) . ' niet meer gestart.') . ' Geplande taken lopen pas als de '
        . (PHP_OS_FAMILY === 'Windows' ? 'Windows Taakplanner hem elke minuut start. Eén keer, in PowerShell als beheerder:' : 'cron hem elke minuut start. Eén keer, in crontab:')
        . '</p><pre class="cma-cron__opdracht" id="cronOpdracht">' . $h($planner->registerCommand()) . '</pre>'
        . '<p><button type="button" class="btn" id="cronKopieer"><span class="lnr lnr-copy"></span> Kopiëren</button></p></lib-message>';
} elseif (!empty($klok['maintenance'])) {
    echo '<lib-message type="info">Onderhoud: de klok tikt, maar er start geen taak tot het onderhoud voorbij is.</lib-message>';
}
if ($planner->loadErrors() !== []) {
    echo '<lib-message type="error"><p>Niet te laden uit ' . $h($planner->tasksDir()) . ':</p><ul>';
    foreach ($planner->loadErrors() as $fout) {
        echo '<li>' . $h($fout) . '</li>';
    }
    echo '</ul></lib-message>';
}

if ($taken === []) {
    echo '<p class="text-muted">Geen taken in ' . $h($planner->tasksDir()) . '.</p>';
} else {
    echo '<lib-table resizable><table><thead><tr><th>Taak</th><th>Status</th><th>Planning</th><th data-type="number">Volgende run</th>'
        . '<th data-type="number">Laatste run</th><th>Resultaat</th><th data-type="number">Logs</th><th data-no-filter></th></tr></thead><tbody>';
    foreach ($taken as $key => $taak) {
        $s = $planner->state($key);
        $aan = $planner->isEnabled($taak);
        $volgende = $planner->nextRun($taak, $nu);
        $status = match (true) {
            $planner->isRunning($key) => '<lib-label type="information">Bezig</lib-label>',
            !empty($s['request']) => '<lib-label type="information">Start bij de volgende tik</lib-label>',
            !$aan => '<lib-label>Uit</lib-label>',
            default => 'Gereed',
        };
        $laatste = isset($s['last_start']) ? (int) $s['last_start'] : null;
        echo '<tr' . ($gekozen === $taak ? ' class="cma-cron__gekozen"' : '') . '>';
        echo '<td><a href="?taak=' . rawurlencode($key) . '" title="' . $h($taak->description()) . '">' . $h($taak->name()) . '</a></td>';
        echo '<td>' . $status . '</td>';
        echo '<td><code>' . $h($taak->schedule()) . '</code></td>';
        echo '<td data-sort-value="' . ($volgende?->getTimestamp() ?? 0) . '">' . $h($volgende ? $moment($volgende->getTimestamp()) : '') . '</td>';
        echo '<td data-sort-value="' . ($laatste ?? 0) . '">' . $h($moment($laatste)) . (isset($s['last_duration']) ? ' <span class="text-muted">(' . $h($duur((int) $s['last_duration'])) . ')</span>' : '') . '</td>';
        echo '<td>' . (isset($s['last_status']) ? $uitkomst((string) $s['last_status']) . ' ' . $h((string) ($s['last_summary'] ?? '')) : '') . '</td>';
        echo '<td data-sort-value="' . $taak->logRetentionDays() . '">' . $taak->logRetentionDays() . ' dagen</td>';
        echo '<td class="cma-cron__knoppen">';
        if ($aan) {
            echo '<button type="button" class="btn cron-actie" data-action="run" data-task="' . $h($key) . '">Nu uitvoeren</button> ';
            echo '<button type="button" class="btn low_prio cron-actie" data-action="disable" data-task="' . $h($key) . '" data-naam="' . $h($taak->name()) . '">Uitzetten</button>';
        } else {
            echo '<button type="button" class="btn cron-actie" data-action="enable" data-task="' . $h($key) . '">Aanzetten</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></lib-table>';
}

if ($gekozen !== null) {
    $key = $gekozen->key();
    $s = $planner->state($key);
    $standaard = $gekozen->enabledOn($planner->environment());
    echo '<h3 class="cma-cron__kop">' . $h($gekozen->name()) . '</h3>';
    echo '<dl class="cma-cron__gegevens">';
    echo '<dt>Wat</dt><dd>' . $h($gekozen->description()) . '</dd>';
    echo '<dt>Opdracht</dt><dd><code>php ' . $h(implode(' ', $gekozen->command())) . '</code></dd>';
    echo '<dt>Hoogstens</dt><dd>' . $h($duur($gekozen->maxRuntime())) . '</dd>';
    if ($planner->isOverridden($gekozen)) {
        echo '<dt>Aan of uit</dt><dd>' . ($planner->isEnabled($gekozen) ? 'Aangezet' : 'Uitgezet') . (($s['enabled_by'] ?? '') !== '' ? ' door ' . $h((string) $s['enabled_by']) : '')
            . (isset($s['enabled_at']) ? ' op ' . $h($momentInZin((int) $s['enabled_at'])) : '') . '; zonder die keuze ' . ($standaard ? 'aan' : 'uit') . ' op deze omgeving</dd>';
    }
    echo '</dl>';

    $runs = $planner->history($key);
    if ($runs === []) {
        echo '<p class="text-muted">Nog niet gedraaid.</p>';
    } else {
        echo '<lib-table resizable><table><thead><tr><th data-type="number">Start</th><th data-type="number">Duur</th><th>Resultaat</th><th>Samenvatting</th>'
            . '<th>Aanleiding</th>' . ($ontwikkelaar ? '<th data-no-filter></th>' : '') . '</tr></thead><tbody>';
        foreach ($runs as $run) {
            $start = (int) $run['start'];
            echo '<tr><td data-sort-value="' . $start . '">' . $h($moment($start)) . '</td>';
            echo '<td data-sort-value="' . (int) ($run['duration'] ?? 0) . '">' . $h($duur((int) ($run['duration'] ?? 0))) . '</td>';
            echo '<td>' . $uitkomst((string) ($run['status'] ?? '')) . '</td>';
            echo '<td>' . $h((string) ($run['summary'] ?? '')) . '</td>';
            echo '<td>' . $h(Scheduler::triggerText((string) ($run['trigger'] ?? ''), (string) ($run['by'] ?? ''))) . '</td>';
            if ($ontwikkelaar) {
                echo '<td><a href="logreader.php?log=taak_' . rawurlencode($key) . '&amp;date=' . date('Y-m-d', $start) . '" title="De log van ' . $h(date('Y-m-d', $start))
                    . ' in Logbestanden lezen"><span class="lnr lnr-list"></span> Log</a></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></lib-table>';
    }
}
?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var KEY = 'cma.cron.melding';
    try {
        var bewaard = JSON.parse(sessionStorage.getItem(KEY) || 'null');
        sessionStorage.removeItem(KEY);
        if (bewaard) { libToast.show(bewaard.tekst, bewaard.type); }
    } catch (e) { /* geen sessionStorage: dan geen melding na het vernieuwen */ }

    var kopieer = document.getElementById('cronKopieer');
    if (kopieer) {
        kopieer.addEventListener('click', function () {
            cmaCopyToClipboard(document.getElementById('cronOpdracht').textContent);
            libToast.success('Opdracht gekopieerd');
        });
    }

    document.querySelectorAll('.cron-actie').forEach(function (knop) {
        knop.addEventListener('click', async function () {
            var actie = this.dataset.action, taak = this.dataset.task;
            if (actie === 'disable') {
                var ok = await libConfirm(this.dataset.naam + ' uitzetten? Hij loopt dan niet meer volgens de planning.', {
                    title: 'Taak uitzetten', confirmText: 'Uitzetten', cancelText: 'Annuleren'
                });
                if (!ok) { return; }
            }
            this.disabled = true;
            try {
                var r = await fetch('../api/cron.php', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: actie, task: taak })
                });
                var antwoord = await r.json();
                if (!antwoord.success) { throw new Error(antwoord.error || 'De actie is mislukt'); }
                try { sessionStorage.setItem(KEY, JSON.stringify({ tekst: antwoord.melding, type: antwoord.waarschuwing ? 'warning' : 'success' })); } catch (e) { /* zie boven */ }
                location.reload();
            } catch (e) {
                this.disabled = false;
                libToast.error(e.message);
            }
        });
    });
});
</script>
