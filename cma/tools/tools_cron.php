<?php
/**
 * Geplande taken — de taken van cma/cron.php (Cma\Cron\Scheduler), zoals de Windows Taakplanner ze toont: per taak aan of uit (een
 * lib-switch) met wat er nu gebeurt, de planning in cron-notatie, de volgende en de laatste run met de uitkomst, en de bewaartermijn van de
 * logs. Aan en uit en Nu uitvoeren gaan via api/cron.php. De naam of het potlood opent de details van de taak in een zijpaneel
 * (tools_cron_taak.php: Instellingen en Historie). Toevoegen legt uit dat een taak een klasse in de code is. Tikt de klok niet, dan staat hier
 * de opdracht om cron.php in de Taakplanner te zetten. Beheerders en hoger.
 */

use App\Library\Server;
use Cma\Cron\Scheduler;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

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
$taken = $planner->tasks();
$nu = new DateTimeImmutable();
$klok = $planner->clock();

$h = static fn(string $s): string => Server::htmlEncode($s);

cma_html_header('Geplande taken');
echo '<body class="contentbody tools tool-cron">';
ob_start();
ToolbarHelper::button('javascript:document.getElementById(\'cronToevoegen\').open()', 'lnr-plus-circle', true, 'Toevoegen', 'Een taak toevoegen');
$acties = ob_get_clean();
ToolbarHelper::tool('Geplande taken', $klok ? 'Laatste tik van de klok: ' . cma_cron_moment($klok['time'], true) : '', $acties);
echo '<div id="c" class="tools">';

if (!$planner->clockTicking()) {
    echo '<lib-message type="warning"><p>' . ($klok === null ? 'De klok tikt niet: cma/cron.php is op deze server nog nooit gestart.'
        : 'De klok tikt niet: cma/cron.php is sinds ' . $h(cma_cron_moment($klok['time'], true)) . ' niet meer gestart.') . ' Geplande taken lopen pas als de '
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
        $details = 'tools_cron_taak.php?taak=' . rawurlencode($key);
        // data-task en de klassen cma-cron__status, __volgende, __laatste en __resultaat: cmaCronBijwerken() werkt die cellen bij
        echo '<tr data-task="' . $h($key) . '">';
        echo '<td><a class="cron-details" href="' . $h($details) . '" data-naam="' . $h($taak->name()) . '" title="' . $h($taak->description()) . '">' . $h($taak->name()) . '</a></td>';
        echo '<td class="cma-cron__aan" data-filter="' . ($aan ? 'Ja' : 'Nee') . '" data-sort="' . ($aan ? 1 : 0) . '"><lib-switch slider class="cron-aan" labels="Aan:Uit"'
            . ($aan ? ' checked' : '') . ' data-task="' . $h($key) . '" data-naam="' . $h($taak->name()) . '" title="' . $h($taak->name()) . ($aan ? ' uitzetten' : ' aanzetten') . '"></lib-switch>'
            . '<span class="cma-cron__status">' . $status . '</span></td>';
        echo '<td><code>' . $h($planner->schedule($taak)) . '</code>' . ($planner->schedule($taak) !== $taak->schedule()
            ? ' <span class="text-muted" title="Standaard: ' . $h($taak->schedule()) . '">gewijzigd</span>' : '') . '</td>';
        echo '<td class="cma-cron__volgende" data-sort="' . ($volgende?->getTimestamp() ?? 0) . '">' . $h(cma_cron_moment($volgende?->getTimestamp())) . '</td>';
        echo '<td class="cma-cron__laatste" data-sort="' . ($laatste ?? 0) . '">' . $h(cma_cron_moment($laatste)) . (isset($s['last_duration']) ? ' <span class="text-muted">(' . $h(cma_cron_duur((int) $s['last_duration'])) . ')</span>' : '') . '</td>';
        echo '<td class="cma-cron__resultaat">' . (isset($s['last_status']) ? cma_cron_uitkomst((string) $s['last_status']) . ' ' . $h((string) ($s['last_summary'] ?? '')) : '') . '</td>';
        echo '<td data-sort="' . $planner->logRetentionDays($taak) . '">' . $planner->logRetentionDays($taak) . ' dagen</td>';
        echo '<td class="cma-cron__knoppen">';
        if ($aan) {
            echo '<button type="button" class="btn cron-actie" data-action="run" data-task="' . $h($key) . '">Nu uitvoeren</button> ';
        }
        echo '<a class="btn cron-details" href="' . $h($details) . '" data-naam="' . $h($taak->name()) . '" title="Instellingen en historie">'
            . '<span class="lnr lnr-pencil"></span></a>';
        echo '</td></tr>';
    }
    echo '</tbody></table></lib-table>';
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
// cmaCronBijwerken:begin
/**
 * Werkt de lijst (document) bij uit een verse kopie van dit scherm (nieuw): per taak de status naast de schakelaar, de volgende en de
 * laatste run en het resultaat, in de cellen zelf. Zo blijven sortering, filter, scrollstand en een open zijpaneel staan. stand onthoudt
 * per taak de status van de vorige keer (taak → tekst van het label, '' als er niets loopt of wacht) en wordt hier bijgewerkt.
 * Geeft de taken die sinds de vorige keer klaar zijn ({naam, type, tekst} voor een toast) en of er nog een loopt of op de klok wacht.
 */
function cmaCronBijwerken(lijst, nieuw, stand) {
    var CELLEN = ['.cma-cron__status', '.cma-cron__volgende', '.cma-cron__laatste', '.cma-cron__resultaat'];
    var tekst = function (el) { return el ? el.textContent.trim() : ''; };
    var rijen = {};
    lijst.querySelectorAll('tr[data-task]').forEach(function (rij) { rijen[rij.dataset.task] = rij; });
    var klaar = [];
    nieuw.querySelectorAll('tr[data-task]').forEach(function (vers) {
        var taak = vers.dataset.task;
        var rij = rijen[taak];
        if (!rij) { return; }
        CELLEN.forEach(function (sel) {
            var oud = rij.querySelector(sel), nu = vers.querySelector(sel);
            if (!oud || !nu || oud.innerHTML === nu.innerHTML) { return; }
            oud.innerHTML = nu.innerHTML;
            if (nu.hasAttribute('data-sort')) { oud.setAttribute('data-sort', nu.getAttribute('data-sort')); }
        });
        var status = tekst(vers.querySelector('.cma-cron__status'));
        if (stand[taak] && !status) {
            var label = vers.querySelector('.cma-cron__resultaat lib-label');
            var uitkomst = tekst(label);
            var samenvatting = tekst(vers.querySelector('.cma-cron__resultaat')).slice(uitkomst.length).trim();
            klaar.push({
                naam: vers.querySelector('a.cron-details').dataset.naam,
                type: label ? label.getAttribute('type') : 'info',
                tekst: uitkomst + (samenvatting ? ': ' + samenvatting : '')
            });
        }
        stand[taak] = status;
    });
    return { klaar: klaar, actief: Object.keys(stand).some(function (t) { return stand[t] !== ''; }) };
}
// cmaCronBijwerken:eind

document.addEventListener('DOMContentLoaded', function () {
    var KEY = 'cma.cron.melding';

    // Loopt er een taak of wacht er een op de volgende tik: elke 10 seconden de lijst bijwerken, tot er niets meer loopt of wacht.
    // Een taak die in die tijd klaar is, meldt zijn uitkomst met een toast.
    var stand = {};
    function straks(actief) { if (actief) { setTimeout(bijwerken, 10000); } }
    async function bijwerken() {
        var actief = true;
        try {
            var r = await fetch(location.href, { cache: 'no-store', credentials: 'same-origin' });
            if (r.ok) {
                var uit = cmaCronBijwerken(document, new DOMParser().parseFromString(await r.text(), 'text/html'), stand);
                uit.klaar.forEach(function (k) { libToast.show(k.naam + ': ' + k.tekst, k.type); });
                actief = uit.actief;
            }
        } catch (e) { /* geen verbinding: de volgende keer opnieuw */ }
        straks(actief);
    }
    straks(cmaCronBijwerken(document, document, stand).actief);
    try {
        var bewaard = JSON.parse(sessionStorage.getItem(KEY) || 'null');
        sessionStorage.removeItem(KEY);
        if (bewaard && bewaard.tekst) { libToast.show(bewaard.tekst, bewaard.type); }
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

    // De details van een taak in een zijpaneel; na Opslaan (dan staat er een melding klaar) dit scherm vernieuwen.
    document.querySelectorAll('.cron-details').forEach(function (link) {
        link.addEventListener('click', function (e) {
            e.preventDefault();
            var adres = new URL(this.getAttribute('href'), location.href);
            // Even breed als een formulier in een zijpaneel (main.js): smaller dan 768px toont de werkbalk alleen iconen
            var paneel = lib_OpenSidePanel(adres.pathname + adres.search, 'cron_taak', Math.round((window.top || window).innerWidth * 0.85), this.dataset.naam);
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
