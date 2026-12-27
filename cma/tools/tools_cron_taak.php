<?php
/**
 * Geplande taken — Wijzigen, in een zijpaneel van tools_cron.php: planning (cron-notatie), maximale looptijd en bewaartermijn van één taak,
 * per server (Cma\Cron\Scheduler::saveSettings, via api/cron.php). Een waarde gelijk aan die van de taak wordt niet bewaard, dus Standaard
 * invullen en Opslaan zet de taak terug. Na Opslaan sluit het paneel en vernieuwt het scherm met een melding. Beheerders en hoger.
 */

use App\Library\Request;
use App\Library\Server;
use Cma\Cron\Scheduler;
use Cma\SecurityHelper;

require_once __DIR__ . '/../bootstrap.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo 'Toegang geweigerd — alleen beheerders.';
    exit;
}

$planner = Scheduler::forSite();
$taak = $planner->task((string) Request::query('taak', ''));
$h = static fn(string $s): string => Server::htmlEncode($s);
// Minuten in het scherm; een standaard die geen hele minuten is, naar boven afgerond (api/cron.php houdt dan de standaard precies)
$minuten = static fn(int $seconden): int => (int) ceil($seconden / 60);

cma_html_header($taak ? $taak->name() . ' wijzigen' : 'Taak wijzigen');
echo '<body class="contentbody tools tool-cron-wijzigen">';
echo '<div id="c" class="tools">';

if ($taak === null) {
    echo '<lib-message type="error">Deze taak bestaat niet (meer) in ' . $h($planner->tasksDir()) . '. Sluit het paneel en vernieuw het scherm.</lib-message>';
} else {
    $standaard = ['schedule' => $taak->schedule(), 'max_runtime_minutes' => (string) $minuten($taak->maxRuntime()),
        'log_retention_days' => (string) $taak->logRetentionDays()];
    $nu = ['schedule' => $planner->schedule($taak), 'max_runtime_minutes' => (string) $minuten($planner->maxRuntime($taak)),
        'log_retention_days' => (string) $planner->logRetentionDays($taak)];
    echo '<form id="cronWijzigen" class="cma-cron-wijzigen" novalidate data-task="' . $h($taak->key()) . '" data-standaard="' . $h((string) json_encode($standaard)) . '">';
    echo '<lib-field label="Planning" name="schedule" required value="' . $h($nu['schedule']) . '" helper="Minuut uur dag maand weekdag; standaard ' . $h($standaard['schedule']) . '"></lib-field>';
    echo '<lib-field label="Maximale looptijd in minuten" name="max_runtime_minutes" type="number" min="1" step="1" required value="' . $h($nu['max_runtime_minutes'])
        . '" helper="Standaard ' . $h($standaard['max_runtime_minutes']) . '"></lib-field>';
    echo '<lib-field label="Logs bewaren in dagen" name="log_retention_days" type="number" min="1" step="1" required value="' . $h($nu['log_retention_days'])
        . '" helper="Standaard ' . $h($standaard['log_retention_days']) . '"></lib-field>';
    echo '<div class="cma-cron-wijzigen__knoppen">'
        . '<button type="button" class="btn btn-cancel" id="cronAnnuleren">Annuleren</button>'
        . '<button type="button" class="btn btn-secondary" id="cronStandaard"' . ($nu === $standaard ? ' hidden' : '') . '>Standaard invullen</button>'
        . '<button type="submit" class="btn btn-primary" id="cronOpslaan">Opslaan</button>'
        . '</div></form>';
}
?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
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
