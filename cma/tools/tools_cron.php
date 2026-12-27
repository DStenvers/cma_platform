<?php
/**
 * Geplande taken — de taken van cma/cron.php (Cma\Cron\Scheduler), zoals de Windows Taakplanner ze toont: per taak de status, de
 * planning in cron-notatie, de volgende en de laatste run met de uitkomst, en de bewaartermijn van de logs; daaronder de historie van de
 * gekozen taak. Aan en uit (een lib-switch) en Nu uitvoeren gaan via api/cron.php; Wijzigen (planning, looptijd, bewaartermijn per server)
 * opent tools_cron_wijzigen.php in een zijpaneel. Toevoegen legt uit dat een taak een klasse in de code is. Tikt de klok niet, dan staat hier
 * de opdracht om cron.php in de Taakplanner te zetten. Beheerders en hoger; de log van een run (Logbestanden lezen) alleen voor ontwikkelaars.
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
ob_start();
ToolbarHelper::button('javascript:document.getElementById(\'cronToevoegen\').open()', 'lnr-plus-circle', true, 'Toevoegen', 'Een taak toevoegen');
$acties = ob_get_clean();
ToolbarHelper::tool('Geplande taken', $klok ? 'Laatste tik van de klok: ' . $momentInZin($klok['time']) : '', $acties);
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
    echo '<lib-table resizable><table><thead><tr><th>Taak</th><th>Aan</th><th>Planning</th><th data-type="number">Volgende run</th>'
        . '<th data-type="number">Laatste run</th><th>Resultaat</th><th data-type="number">Logs</th><th data-no-filter></th></tr></thead><tbody>';
    foreach ($taken as $key => $taak) {
        $s = $planner->state($key);
        $aan = $planner->isEnabled($taak);
        $volgende = $planner->nextRun($taak, $nu);
        // Naast de schakelaar: wat er nu gebeurt
        $status = match (true) {
            $planner->isRunning($key) => ' <lib-label type="information">Bezig</lib-label>',
            !empty($s['request']) => ' <lib-label type="information">Start bij de volgende tik</lib-label>',
            default => '',
        };
        $laatste = isset($s['last_start']) ? (int) $s['last_start'] : null;
        echo '<tr' . ($gekozen === $taak ? ' class="cma-cron__gekozen"' : '') . '>';
        echo '<td><a href="?taak=' . rawurlencode($key) . '" title="' . $h($taak->description()) . '">' . $h($taak->name()) . '</a></td>';
        echo '<td class="cma-cron__aan" data-filter="' . ($aan ? 'Ja' : 'Nee') . '" data-sort="' . ($aan ? 1 : 0) . '"><lib-switch slider class="cron-aan" labels="Aan:Uit"'
            . ($aan ? ' checked' : '') . ' data-task="' . $h($key) . '" data-naam="' . $h($taak->name()) . '" title="' . $h($taak->name()) . ($aan ? ' uitzetten' : ' aanzetten') . '"></lib-switch>'
            . $status . '</td>';
        echo '<td><code>' . $h($planner->schedule($taak)) . '</code>' . ($planner->schedule($taak) !== $taak->schedule()
            ? ' <span class="text-muted" title="Standaard: ' . $h($taak->schedule()) . '">gewijzigd</span>' : '') . '</td>';
        echo '<td data-sort="' . ($volgende?->getTimestamp() ?? 0) . '">' . $h($volgende ? $moment($volgende->getTimestamp()) : '') . '</td>';
        echo '<td data-sort="' . ($laatste ?? 0) . '">' . $h($moment($laatste)) . (isset($s['last_duration']) ? ' <span class="text-muted">(' . $h($duur((int) $s['last_duration'])) . ')</span>' : '') . '</td>';
        echo '<td>' . (isset($s['last_status']) ? $uitkomst((string) $s['last_status']) . ' ' . $h((string) ($s['last_summary'] ?? '')) : '') . '</td>';
        echo '<td data-sort="' . $planner->logRetentionDays($taak) . '">' . $planner->logRetentionDays($taak) . ' dagen</td>';
        echo '<td class="cma-cron__knoppen">';
        if ($aan) {
            echo '<button type="button" class="btn cron-actie" data-action="run" data-task="' . $h($key) . '">Nu uitvoeren</button> ';
        }
        echo '<button type="button" class="btn cron-wijzig" data-task="' . $h($key) . '" data-naam="' . $h($taak->name()) . '" title="Planning, looptijd en bewaartermijn wijzigen">'
            . '<span class="lnr lnr-pencil"></span></button>';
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
    echo '<dt>Hoogstens</dt><dd>' . $h($duur($planner->maxRuntime($gekozen))) . '</dd>';
    if ($planner->isChanged($gekozen)) {
        echo '<dt>Gewijzigd</dt><dd>' . (($s['changed_by'] ?? '') !== '' ? 'Door ' . $h((string) $s['changed_by']) . ' op ' : 'Op ') . $h($momentInZin((int) ($s['changed_at'] ?? 0)))
            . '; standaard ' . $h($gekozen->schedule()) . ', hoogstens ' . $h($duur($gekozen->maxRuntime())) . ', logs ' . $gekozen->logRetentionDays() . ' dagen</dd>';
    }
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
            echo '<tr><td data-sort="' . $start . '">' . $h($moment($start)) . '</td>';
            echo '<td data-sort="' . (int) ($run['duration'] ?? 0) . '">' . $h($duur((int) ($run['duration'] ?? 0))) . '</td>';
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
$map = str_replace('\\', '/', $planner->tasksDir());
$wortel = str_replace('\\', '/', $planner->root()) . '/';
$map = str_starts_with($map, $wortel) ? substr($map, strlen($wortel)) : $map;
$voorbeeld = <<<'PHP'
final class OpruimenTask extends \Cma\Cron\Task
{
    public function key(): string { return 'opruimen'; }
    public function name(): string { return 'Opruimen'; }
    public function description(): string { return 'Wat de taak doet, in één zin.'; }
    public function schedule(): string { return '0 6 * * *'; }
    public function command(): array { return ['{map}/opruimen.php']; }
}
PHP;
$voorbeeld = str_replace('{map}', $map, $voorbeeld);
?>
</div>
<lib-dialog id="cronToevoegen" heading="Een taak toevoegen" size="large">
    <p>Een taak is een klasse in de code van de site, zodat hij met de site meegaat naar test en productie: een bestand
        <code><?= $h($map) ?>/&lt;Naam&gt;Task.php</code> met de klasse <code>&lt;Naam&gt;Task</code>, die <code>Cma\Cron\Task</code> uitbreidt.
        Zodra het bestand er staat, staat de taak in deze lijst; planning, looptijd en bewaartermijn zijn daarna hier te wijzigen.</p>
    <pre class="cma-cron__voorbeeld"><code><?= $h($voorbeeld) ?></code></pre>
    <p><a href="documentation.php?topic=cron#cron-toevoegen">Een taak toevoegen in de documentatie</a>: alle methoden, aan of uit per omgeving en de uitkomst van een run.</p>
</lib-dialog>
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

    // De actie naar api/cron.php; gelukt: de melding voor na het vernieuwen bewaren en vernieuwen.
    async function stuur(actie, taak) {
        var r = await fetch('../api/cron.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: actie, task: taak })
        });
        var antwoord = await r.json();
        if (!antwoord.success) { throw new Error(antwoord.error || 'De actie is mislukt'); }
        try { sessionStorage.setItem(KEY, JSON.stringify({ tekst: antwoord.melding, type: antwoord.waarschuwing ? 'warning' : 'success' })); } catch (e) { /* zie boven */ }
        location.reload();
    }

    document.querySelectorAll('.cron-actie').forEach(function (knop) {
        knop.addEventListener('click', async function () {
            this.disabled = true;
            try {
                await stuur(this.dataset.action, this.dataset.task);
            } catch (e) {
                this.disabled = false;
                libToast.error(e.message);
            }
        });
    });

    document.querySelectorAll('lib-switch.cron-aan').forEach(function (schakelaar) {
        schakelaar.addEventListener('change', async function (e) {
            var aan = e.detail.checked;
            if (!aan) {
                var ok = await libConfirm(this.dataset.naam + ' uitzetten? Hij loopt dan niet meer volgens de planning.', {
                    title: 'Taak uitzetten', confirmText: 'Uitzetten', cancelText: 'Annuleren'
                });
                if (!ok) { this.checked = true; return; }
            }
            this.disabled = true;
            try {
                await stuur(aan ? 'enable' : 'disable', this.dataset.task);
            } catch (err) {
                this.checked = !aan;
                this.disabled = false;
                libToast.error(err.message);
            }
        });
    });

    // Wijzigen in een zijpaneel; na Opslaan (dan staat er een melding klaar) dit scherm vernieuwen.
    document.querySelectorAll('.cron-wijzig').forEach(function (knop) {
        knop.addEventListener('click', function () {
            var adres = new URL('tools_cron_wijzigen.php?taak=' + encodeURIComponent(this.dataset.task), location.href);
            var paneel = lib_OpenSidePanel(adres.pathname + adres.search, 'cron_wijzigen', 480, this.dataset.naam + ' wijzigen');
            if (!paneel) { return; }
            var wacht = setInterval(function () {
                if (paneel.isConnected) { return; }
                clearInterval(wacht);
                var bewaard = null;
                try { bewaard = sessionStorage.getItem(KEY); } catch (e) { /* zie boven */ }
                if (bewaard) { location.reload(); }
            }, 300);
        });
    });
});
</script>
