<?php
/**
 * Geplande taken — de details van één taak, in een zijpaneel van tools_cron.php (de naam of het potlood in de lijst), met twee tabbladen.
 *   Instellingen: wat de taak doet, de opdracht, wie hem aan- of uitzette of wijzigde, en het formulier voor planning (cron-notatie),
 *     maximale looptijd en bewaartermijn per server (Cma\Cron\Scheduler::saveSettings, via api/cron.php). Een waarde gelijk aan die van de
 *     taak wordt niet bewaard, dus Standaard invullen en Opslaan zet de taak terug. Na Opslaan sluit het paneel en vernieuwt het scherm.
 *   Historie: de runs (start, duur, uitkomst, samenvatting, aanleiding); voor ontwikkelaars met de log van die dag in Logbestanden lezen.
 * Zonder runs is er geen tabblad Historie, alleen de instellingen. Beheerders en hoger.
 */

use App\Library\Request;
use App\Library\Server;
use Cma\Cron\Scheduler;
use Cma\SecurityHelper;

require_once __DIR__ . '/../bootstrap.inc';
require_once __DIR__ . '/tools_cron.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo 'Toegang geweigerd — alleen beheerders.';
    exit;
}

$planner = Scheduler::forSite();
$taak = $planner->task((string) Request::query('taak', ''));
$ontwikkelaar = SecurityHelper::isDeveloper();
$h = static fn(string $s): string => Server::htmlEncode($s);
// Minuten in het scherm; een standaard die geen hele minuten is, naar boven afgerond (api/cron.php houdt dan de standaard precies)
$minuten = static fn(int $seconden): int => (int) ceil($seconden / 60);

cma_html_header($taak ? $taak->name() : 'Geplande taak');
echo '<body class="contentbody tools tool-cron-taak">';
echo '<div id="c" class="tools">';

if ($taak === null) {
    echo '<lib-message type="error">Deze taak bestaat niet (meer) in ' . $h($planner->tasksDir()) . '. Sluit het paneel en vernieuw het scherm.</lib-message>';
} else {
    $key = $taak->key();
    $s = $planner->state($key);

    ob_start();
    echo '<dl class="cma-cron__gegevens">';
    echo '<dt>Wat</dt><dd>' . $h($taak->description()) . '</dd>';
    echo '<dt>Opdracht</dt><dd><code>php ' . $h(implode(' ', $taak->command())) . '</code></dd>';
    if ($planner->isOverridden($taak)) {
        echo '<dt>Aan of uit</dt><dd>' . ($planner->isEnabled($taak) ? 'Aangezet' : 'Uitgezet') . (($s['enabled_by'] ?? '') !== '' ? ' door ' . $h((string) $s['enabled_by']) : '')
            . (isset($s['enabled_at']) ? ' op ' . $h(cma_cron_moment((int) $s['enabled_at'], true)) : '') . '; zonder die keuze '
            . ($taak->enabledOn($planner->environment()) ? 'aan' : 'uit') . ' op deze omgeving</dd>';
    }
    if ($planner->isChanged($taak)) {
        echo '<dt>Gewijzigd</dt><dd>' . (($s['changed_by'] ?? '') !== '' ? 'Door ' . $h((string) $s['changed_by']) . ' op ' : 'Op ')
            . $h(cma_cron_moment((int) ($s['changed_at'] ?? 0), true)) . '</dd>';
    }
    echo '</dl>';

    $standaard = ['schedule' => $taak->schedule(), 'max_runtime_minutes' => (string) $minuten($taak->maxRuntime()),
        'log_retention_days' => (string) $taak->logRetentionDays()];
    $nu = ['schedule' => $planner->schedule($taak), 'max_runtime_minutes' => (string) $minuten($planner->maxRuntime($taak)),
        'log_retention_days' => (string) $planner->logRetentionDays($taak)];
    echo '<form id="cronWijzigen" class="cma-cron-taak__formulier" novalidate data-task="' . $h($key) . '" data-standaard="' . $h((string) json_encode($standaard)) . '">';
    echo '<lib-field label="Planning" name="schedule" required value="' . $h($nu['schedule']) . '" helper="Minuut uur dag maand weekdag; standaard ' . $h($standaard['schedule']) . '"></lib-field>';
    echo '<lib-field label="Maximale looptijd in minuten" name="max_runtime_minutes" type="number" min="1" step="1" required value="' . $h($nu['max_runtime_minutes'])
        . '" helper="Standaard ' . $h($standaard['max_runtime_minutes']) . '"></lib-field>';
    echo '<lib-field label="Logs bewaren in dagen" name="log_retention_days" type="number" min="1" step="1" required value="' . $h($nu['log_retention_days'])
        . '" helper="Standaard ' . $h($standaard['log_retention_days']) . '"></lib-field>';
    echo '<div class="cma-cron-taak__knoppen">'
        . '<button type="button" class="btn btn-cancel" id="cronAnnuleren">Annuleren</button>'
        . '<button type="button" class="btn btn-secondary" id="cronStandaard"' . ($nu === $standaard ? ' hidden' : '') . '>Standaard invullen</button>'
        . '<button type="submit" class="btn btn-primary" id="cronOpslaan">Opslaan</button>'
        . '</div></form>';
    $instellingen = (string) ob_get_clean();

    $runs = $planner->history($key);
    if ($runs === []) {
        echo $instellingen;
    } else {
        ob_start();
        echo '<lib-table resizable><table><thead><tr><th data-type="number">Start</th><th data-type="number">Duur</th><th>Resultaat</th><th>Samenvatting</th>'
            . '<th>Aanleiding</th>' . ($ontwikkelaar ? '<th data-no-filter></th>' : '') . '</tr></thead><tbody>';
        foreach ($runs as $run) {
            $start = (int) $run['start'];
            echo '<tr><td class="cma-cron__kort" data-sort="' . $start . '">' . $h(cma_cron_moment($start)) . '</td>';
            echo '<td class="cma-cron__kort" data-sort="' . (int) ($run['duration'] ?? 0) . '">' . $h(cma_cron_duur((int) ($run['duration'] ?? 0))) . '</td>';
            echo '<td>' . cma_cron_uitkomst((string) ($run['status'] ?? '')) . '</td>';
            echo '<td>' . $h((string) ($run['summary'] ?? '')) . '</td>';
            echo '<td>' . $h(Scheduler::triggerText((string) ($run['trigger'] ?? ''), (string) ($run['by'] ?? ''))) . '</td>';
            if ($ontwikkelaar) {
                // Logbestanden lezen is een eigen tool, geen inhoud voor dit paneel: in het hele venster (het script hieronder opent hem in de CMA-schil)
                $log = 'log=taak_' . rawurlencode($key) . '&date=' . date('Y-m-d', $start);
                echo '<td class="cma-cron__kort"><a class="cron-log" href="' . $h('logreader.php?' . $log) . '" target="_top" data-schil="' . $h('tools.php?tool=logs&' . $log) . '" title="De log van '
                    . $h(cma_cron_moment($start, true)) . ' in Logbestanden lezen"><span class="lnr lnr-list"></span> Log</a></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></lib-table>';
        $historie = (string) ob_get_clean();
        echo '<cma-tabs tabs="' . $h((string) json_encode(['Instellingen', 'Historie'])) . '"><div slot="tab-0">' . $instellingen . '</div><div slot="tab-1">' . $historie . '</div></cma-tabs>';
    }
}
?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // De log van een run: in de CMA-schil via loadPage (menu en adresbalk bewegen mee), en het paneel gaat dicht
    document.querySelectorAll('.cron-log').forEach(function (link) {
        link.addEventListener('click', function (e) {
            var schil = window.top;
            // Buiten de schil (geen contentArea) de gewone link, met target _top
            if (!schil.document.getElementById('contentArea') || typeof schil.loadPage !== 'function') { return; }
            e.preventDefault();
            schil.loadPage(this.dataset.schil);
            lib_CloseSidePanel();
        });
    });

    var form = document.getElementById('cronWijzigen');
    var annuleren = document.getElementById('cronAnnuleren');
    if (!form) { return; }
    var standaard = JSON.parse(form.dataset.standaard);
    var knopStandaard = document.getElementById('cronStandaard');

    // Standaard invullen alleen als er iets van de standaard afwijkt
    function toonStandaardKnop() {
        knopStandaard.hidden = Object.keys(standaard).every(function (veld) {
            return String(form.elements[veld].value).trim().replace(/\s+/g, ' ') === standaard[veld];
        });
    }
    form.addEventListener('input', toonStandaardKnop);
    knopStandaard.addEventListener('click', function () {
        Object.keys(standaard).forEach(function (veld) { form.elements[veld].value = standaard[veld]; });
        form_errors_show(form, {});
        toonStandaardKnop();
        form.elements.schedule.focus();
    });
    annuleren.addEventListener('click', function () { lib_CloseSidePanel(); });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        if (!form_valid(form)) { return; }
        var opslaan = document.getElementById('cronOpslaan');
        opslaan.disabled = true;
        try {
            var r = await fetch('../api/cron.php', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'save', task: form.dataset.task, schedule: form.elements.schedule.value,
                    max_runtime_minutes: form.elements.max_runtime_minutes.value, log_retention_days: form.elements.log_retention_days.value
                })
            });
            var antwoord = await r.json();
            if (antwoord.errors) {
                form_errors_show(form, antwoord.errors);
                opslaan.disabled = false;
                return;
            }
            if (!antwoord.success) { throw new Error(antwoord.error || 'Bewaren is mislukt'); }
            // Het scherm eronder vernieuwt zodra het paneel dicht is en toont dan deze melding (tools_cron.php)
            try { sessionStorage.setItem('cma.cron.melding', JSON.stringify({ tekst: antwoord.melding, type: 'success' })); } catch (err) { /* geen sessionStorage */ }
            if (window.top === window) {
                libToast.success(antwoord.melding);   // los geopend, niet in een zijpaneel
                opslaan.disabled = false;
                return;
            }
            lib_CloseSidePanel(true);
        } catch (err) {
            opslaan.disabled = false;
            libToast.error(err.message);
        }
    });
});
</script>
</body>
</html>
