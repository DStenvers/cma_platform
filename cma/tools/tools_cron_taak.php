<?php
/**
 * Geplande taken — de details van één taak, in een zijpaneel van tools_cron.php (de naam of het potlood in de lijst), opgebouwd als een
 * record in form.php: de werkbalk (Opslaan, Opslaan & sluiten, Annuleren, Standaard invullen), de velden in #maintable, wie het laatst
 * iets wijzigde (.last-modified), en onderaan, onder de sleepbalk, het tabblad Historie met het aantal runs.
 *
 * Velden: wat de taak doet, de opdracht, aan of uit (wie hem aan- of uitzette), en de planning (cron-notatie), maximale looptijd en
 * bewaartermijn per server (Cma\Cron\Scheduler::saveSettings, via api/cron.php). Een waarde gelijk aan die van de taak wordt niet
 * bewaard, dus Standaard invullen en Opslaan zet de taak terug. Opslaan houdt het paneel open (en vernieuwt het), Opslaan & sluiten sluit
 * het; het scherm eronder vernieuwt zodra het paneel dicht is. Historie: de runs (start, duur, uitkomst, samenvatting, aanleiding), voor
 * ontwikkelaars met de log van die dag in Logbestanden lezen; zonder runs geen tabblad. Beheerders en hoger.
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
$runs = $taak === null ? [] : $planner->history($taak->key());

cma_html_header($taak ? $taak->name() : 'Geplande taak');
// De klassen van een record in form.php (form.css): één record, zonder lijst; met runs ook het deel onder de sleepbalk
echo '<body class="cma-form mode-detail has-record popup tools tool-cron-taak' . ($runs !== [] ? ' has-subform' : '') . '">';

if ($taak === null) {
    echo '<div id="c" class="tools"><lib-message type="error">Deze taak bestaat niet (meer) in ' . $h($planner->tasksDir())
        . '. Sluit het paneel en vernieuw het scherm.</lib-message></div></body></html>';
    exit;
}

$key = $taak->key();
$s = $planner->state($key);
$standaard = ['schedule' => $taak->schedule(), 'max_runtime_minutes' => (string) $minuten($taak->maxRuntime()),
    'log_retention_days' => (string) $taak->logRetentionDays()];
$nu = ['schedule' => $planner->schedule($taak), 'max_runtime_minutes' => (string) $minuten($planner->maxRuntime($taak)),
    'log_retention_days' => (string) $planner->logRetentionDays($taak)];
$knop = static fn(string $id, string $icoon, string $tekst, string $title, string $klasse = ''): string =>
    '<span class="tb-btn responsive-btn' . ($klasse !== '' ? ' ' . $klasse : '') . '" id="' . $id . '" title="' . $h($title) . '"><a href="#"><span class="lnr ' . $icoon
    . '"></span><span class="btn-text">' . $h($tekst) . '</span></a></span>';
$rij = static fn(string $label, string $waarde, string $veld = ''): string =>
    '<tr' . ($veld !== '' ? ' data-field-row="' . $veld . '"' : '') . '><td class="c1_g">' . $label . '</td><td class="c2_g">' . $waarde . '</td></tr>';
?>
<div class="form-layout">
<main class="detail-panel" id="detailPanel">
    <div id="detailToolbar" class="toolbar"><div class="toolbar-left">
        <?= $knop('toolbar_save', 'lnr-save', 'Opslaan', 'De planning, looptijd en bewaartermijn opslaan', 'muted') ?>
        <?= $knop('toolbar_saveclose', 'lnr-save', 'Opslaan & sluiten', 'Opslaan en het paneel sluiten', 'muted') ?>
        <?= $knop('toolbar_cancel', 'lnr-undo', 'Annuleren', 'De wijzigingen ongedaan maken') ?>
        <span class="tb-sep"></span>
        <?= $knop('cronStandaard', 'lnr-history', 'Standaard invullen', 'De standaard van de taak invullen; met Opslaan geldt die weer', 'tb-btn--tekst') ?>
    </div></div>
    <div class="detail-content" id="detailContent">
<?php
if ($planner->isChanged($taak)) {
    echo '<div class="last-modified"><span class="modified-label">Laatst gewijzigd: </span><span class="modified-user">' . $h((string) ($s['changed_by'] ?? ''))
        . '</span><span class="modified-date">' . $h(cma_cron_moment((int) ($s['changed_at'] ?? 0))) . '</span></div>';
}
echo '<form id="cronWijzigen" novalidate data-task="' . $h($key) . '" data-standaard="' . $h((string) json_encode($standaard)) . '">';
echo '<table id="maintable" cellspacing="0" cellpadding="0"><tbody>';
echo $rij('Wat', $h($taak->description()));
echo $rij('Opdracht', '<code>php ' . $h(implode(' ', $taak->command())) . '</code>');
$aan = $planner->isEnabled($taak) ? 'Aan' : 'Uit';
if ($planner->isOverridden($taak)) {
    $aan .= '<span class="postcaption-inline">' . ($planner->isEnabled($taak) ? 'aangezet' : 'uitgezet')
        . (($s['enabled_by'] ?? '') !== '' ? ' door ' . $h((string) $s['enabled_by']) : '')
        . (isset($s['enabled_at']) ? ' op ' . $h(cma_cron_moment((int) $s['enabled_at'], true)) : '')
        . '; zonder die keuze ' . ($taak->enabledOn($planner->environment()) ? 'aan' : 'uit') . ' op deze omgeving</span>';
}
echo $rij('Aan of uit', $aan);
echo $rij('Planning', '<input type="text" name="schedule" data-label="Planning" data-required="J" size="24" value="' . $h($nu['schedule']) . '">'
    . '<span class="postcaption-inline">minuut uur dag maand weekdag; standaard ' . $h($standaard['schedule']) . '</span>', 'schedule');
echo $rij('Maximale looptijd', '<input type="text" class="cma-cron-taak__getal" name="max_runtime_minutes" data-label="Maximale looptijd" data-required="J"'
    . ' data-validation-type="number" size="6" value="' . $h($nu['max_runtime_minutes']) . '" onkeydown="return lib_form_digitsonly(event);">'
    . '<span class="postcaption-inline">minuten; standaard ' . $h($standaard['max_runtime_minutes']) . '</span>', 'max_runtime_minutes');
echo $rij('Logs bewaren', '<input type="text" class="cma-cron-taak__getal" name="log_retention_days" data-label="Logs bewaren" data-required="J"'
    . ' data-validation-type="number" size="6" value="' . $h($nu['log_retention_days']) . '" onkeydown="return lib_form_digitsonly(event);">'
    . '<span class="postcaption-inline">dagen; standaard ' . $h($standaard['log_retention_days']) . '</span>', 'log_retention_days');
echo '</tbody></table></form>';
?>
    </div>
<?php if ($runs !== []) { ?>
    <cma-fold class="fold-horizontal" orientation="horizontal" target=".subform-section" reverse min-size="120" collapsed-size="120" max-size="800" default-size="250" storage-key="cron_taak_foldH"></cma-fold>
    <div class="subform-section" id="subformSection">
        <cma-tabs id="subformTabs" selected="0"><tab-item title="Historie" data-count="<?= count($runs) ?>"></tab-item></cma-tabs>
        <div class="subform-content" id="subformContent">
<?php
    echo '<lib-table resizable><table><thead><tr><th data-type="datetime">Start</th><th data-type="number">Duur</th><th>Resultaat</th><th>Samenvatting</th>'
        . '<th>Aanleiding</th>' . ($ontwikkelaar ? '<th data-no-filter></th>' : '') . '</tr></thead><tbody>';
    foreach ($runs as $run) {
        $start = (int) $run['start'];
        // Sorteren en het van/tot-filter van een datumkolom lezen data-sort; de cel toont het moment als tekst (vandaag 12:07)
        echo '<tr><td class="cma-cron__kort" data-sort="' . date('Y-m-d H:i:s', $start) . '">' . $h(cma_cron_moment($start)) . '</td>';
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
?>
        </div>
    </div>
<?php } ?>
</main>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var KEY = 'cma.cron.melding';   // het scherm eronder (tools_cron.php) vernieuwt als dit gezet is zodra het paneel dicht is
    var EIGEN = 'cma.cron.taak.melding';   // de melding van Opslaan, na het vernieuwen van dit paneel
    var inPaneel = window.top !== window;
    try {
        var bewaard = sessionStorage.getItem(EIGEN);
        sessionStorage.removeItem(EIGEN);
        if (bewaard) { libToast.success(bewaard); }
    } catch (e) { /* geen sessionStorage: dan geen melding na het vernieuwen */ }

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
    var standaard = JSON.parse(form.dataset.standaard);
    var velden = Object.keys(standaard);
    var waarde = function (veld) { return String(form.elements[veld].value).trim().replace(/\s+/g, ' '); };
    var geladen = {};
    velden.forEach(function (veld) { geladen[veld] = waarde(veld); });
    var layout = document.querySelector('.form-layout');
    var knoppen = ['toolbar_save', 'toolbar_saveclose'].map(function (id) { return document.getElementById(id); });
    var knopStandaard = document.getElementById('cronStandaard');

    // De gewijzigd-stand van een record in form.php (form.css): Opslaan gedempt of rood ('muted'/'dirty'), Annuleren gedempt zolang
    // .form-layout niet .is-dirty is; Standaard invullen alleen als er iets afwijkt
    function toonStand() {
        var gewijzigd = velden.some(function (veld) { return waarde(veld) !== geladen[veld]; });
        layout.classList.toggle('is-dirty', gewijzigd);
        knoppen.forEach(function (k) {
            k.classList.toggle('muted', !gewijzigd);
            k.classList.toggle('dirty', gewijzigd);
        });
        knopStandaard.hidden = velden.every(function (veld) { return waarde(veld) === standaard[veld]; });
    }
    form.addEventListener('input', toonStand);
    toonStand();

    function vul(waarden) {
        velden.forEach(function (veld) { form.elements[veld].value = waarden[veld]; });
        form_errors_show(form, {});
        toonStand();
    }
    knopStandaard.addEventListener('click', function (e) { e.preventDefault(); vul(standaard); form.elements.schedule.focus(); });
    document.getElementById('toolbar_cancel').addEventListener('click', function (e) { e.preventDefault(); vul(geladen); });

    async function opslaan(sluiten) {
        if (!form_valid(form)) { return; }
        knoppen.forEach(function (k) { k.classList.add('muted'); });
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
                toonStand();
                return;
            }
            if (!antwoord.success) { throw new Error(antwoord.error || 'Bewaren is mislukt'); }
            // Sluiten: het scherm eronder toont de melding na het vernieuwen. Openhouden: de melding nu, en het scherm eronder vernieuwt
            // straks zonder melding.
            try { sessionStorage.setItem(KEY, JSON.stringify(sluiten && inPaneel ? { tekst: antwoord.melding, type: 'success' } : { tekst: '' })); } catch (err) { /* geen sessionStorage */ }
            if (sluiten && inPaneel) {
                lib_CloseSidePanel(true);
                return;
            }
            try { sessionStorage.setItem(EIGEN, antwoord.melding); } catch (err) { /* geen sessionStorage */ }
            location.reload();
        } catch (err) {
            toonStand();
            libToast.error(err.message);
        }
    }
    document.getElementById('toolbar_save').addEventListener('click', function (e) { e.preventDefault(); opslaan(false); });
    document.getElementById('toolbar_saveclose').addEventListener('click', function (e) { e.preventDefault(); opslaan(true); });
    form.addEventListener('submit', function (e) { e.preventDefault(); opslaan(false); });
});
</script>
</body>
</html>
