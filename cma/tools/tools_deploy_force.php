<?php
/**
 * Deployment forceren — start a deploy by hand, without a git push.
 *
 * Sends the same HMAC-signed push payload GitHub sends to this site's own
 * /deploy.php, so every gate and step of the normal deploy (branch check, pull,
 * composer, test gate, migrations, recycle, log) runs unchanged. The secret is
 * read server-side from the active env file and never reaches the browser.
 * deploy.php answers immediately and finishes in the background; progress is
 * read from the public /deploy_status.php; the output of the last run (the whole run, not only the 40 lines deploy_status.php returns)
 * comes from the deploy log itself via ?action=log (Cma\Services\DeployLog) and is shown as a console, like Platform updates.
 */

use App\Library\Request;
use App\Library\Response;
use App\Library\Server;
use Cma\SecurityHelper;
use Cma\Services\DeployLog;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';

if (!SecurityHelper::isDeveloper()) {
    echo '<lib-message type="error">Geen toegang</lib-message>';
    exit;
}

$siteRoot = dirname(__DIR__, 2);

$env = [];
foreach (['.env', '.env.production', '.env.acceptance', '.env.test', '.env.local'] as $cand) {
    if (!is_file($siteRoot . '/' . $cand)) {
        continue;
    }
    foreach ((array) file($siteRoot . '/' . $cand, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\"'");
    }
    break;
}
$secret = $env['DEPLOY_SECRET'] ?? '';
$branch = ($env['DEPLOY_BRANCH'] ?? '') !== '' ? $env['DEPLOY_BRANCH'] : 'main';
// De uitvoer van de laatste run, voor de console onder de knop.
if (Request::query('action', '') === 'log') {
    Response::noCache();
    Response::json(DeployLog::laatsteRun($siteRoot . '/.logs/deploy/deploy.log'));
    exit;
}

$deployUrl = (Server::getVar('HTTPS', 'off') !== 'off' ? 'https://' : 'http://') . Server::getVar('HTTP_HOST', '') . '/deploy.php';

if (Request::method() === 'POST' && Request::post('action', '') === 'run') {
    Response::noCache();
    if ($secret === '') {
        Response::json(['success' => false, 'error' => 'DEPLOY_SECRET is niet ingesteld (Deploy setup).']);
        exit;
    }
    $query = [];
    if (Request::post('forcerefresh', '') === 'Y') {
        $query['forcerefresh'] = 'Y';
    }
    if (Request::post('nocomposer', '') === 'Y') {
        $query['nocomposer'] = 'Y';
    }
    $payload = json_encode(['ref' => 'refs/heads/' . $branch, 'forced_by' => SecurityHelper::getCurrentUserId()]);
    $ch = curl_init($deployUrl . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $payload, $secret),
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    // The JSON helper does not stop the script: without this exit the whole tool page followed the JSON, so the browser could not read the
    // answer and said "Starten mislukt" while the deploy had started.
    Response::json([
        'success' => $err === '' && $code >= 200 && $code < 300,
        'error'   => $err !== '' ? $err : ($code < 200 || $code >= 300 ? 'deploy.php antwoordde HTTP ' . $code . ': ' . trim(strip_tags($body)) : ''),
    ]);
    exit;
}

cma_html_header('Deployment forceren');
echo '<body class="contentbody tools tool-deploy-force">';
ToolbarHelper::tool('Deployment forceren', 'Start nu een deploy, zonder git push');
echo '<div id="c" class="tools">';

if ($secret === '') {
    echo '<lib-message type="error">DEPLOY_SECRET is niet ingesteld; stel die eerst in via Deploy setup.</lib-message>';
} else {
    echo '<p>Haalt branch <code>' . Server::htmlEncode($branch) . '</code> binnen en doorloopt dezelfde stappen als een deploy na een push '
       . '(pull, composer, tests, migraties, herstart). De site is tijdens de herstart even niet bereikbaar.</p>';
    echo '<p><label><input type="checkbox" id="forcerefresh"> Composer-cache eerst legen (een zojuist gepushte tag wordt anders gemist)</label></p>';
    echo '<p><label><input type="checkbox" id="nocomposer"> Composer overslaan (alleen git pull en herstart)</label></p>';
    echo '<p><button type="button" class="btn btn-primary" id="deployStart"><span class="lnr lnr-rocket"></span> Deployment starten</button></p>';
}
// De laatste deployment: hoe hij afliep en zijn hele uitvoer, ook als je het scherm later opent.
echo '<div id="deployStatus"></div>';
echo '<div id="deployUitvoer" hidden><h3>Uitvoer van de laatste deployment</h3><div class="log-output" id="deployLog"></div></div>';
echo '<p><a class="btn" href="logreader.php?log=deploy"><span class="lnr lnr-file-empty"></span> Het hele deploy-log</a></p>';
?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var knop = document.getElementById('deployStart');
    var uit = document.getElementById('deployStatus');
    var blok = document.getElementById('deployUitvoer');
    var console_ = document.getElementById('deployLog');
    var bezig = false;
    function toon(type, tekst) {
        uit.innerHTML = '<lib-message type="' + type + '"></lib-message>';
        uit.firstChild.textContent = tekst;
    }
    // Een regel uit het log, gekleurd zoals de console van Platform updates.
    function regelKlasse(r) {
        if (/FAILED|fatal:|\bERROR\b|\bError\b|EXIT: [1-9]|EXIT: -/.test(r)) { return 'log-error'; }
        if (/, OK\)|EXIT: 0\b|\bOK\b: /.test(r)) { return 'log-success'; }
        if (/warning|WARN/i.test(r)) { return 'log-warning'; }
        if (/^deploy (started|ended):|\bRUN: /.test(r)) { return 'log-heading'; }
        return '';
    }
    function toonLog(a) {
        if (!a || !a.gevonden) { blok.hidden = true; return; }
        var onderaan = console_.scrollHeight - console_.scrollTop - console_.clientHeight < 40;
        var frag = document.createDocumentFragment();
        if (a.ingekort) {
            var k = document.createElement('div');
            k.className = 'log-warning';
            k.textContent = '(het begin van deze run staat alleen in het hele deploy-log)';
            frag.appendChild(k);
        }
        a.regels.forEach(function (r) {
            var d = document.createElement('div');
            var kl = regelKlasse(r);
            if (kl) { d.className = kl; }
            d.textContent = r === '' ? '\u00a0' : r;
            frag.appendChild(d);
        });
        console_.replaceChildren(frag);
        blok.hidden = false;
        if (onderaan || bezig) { console_.scrollTop = console_.scrollHeight; }
    }
    function laadLog() {
        return fetch(location.pathname + '?action=log', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(toonLog)
            .catch(function () { /* de status hierboven zegt al wat er is; de console blijft dan staan zoals hij was */ });
    }
    function statusTekst(s) {
        var c = s.commit && s.commit !== 'unknown' ? ' (commit ' + s.commit + ')' : '';
        if (s.status === 'RUNNING') { return ['info', 'Deployment bezig' + c + (s.started_at ? ', gestart ' + s.started_at : '')]; }
        if (s.status === 'FAILED') { return ['error', 'De laatste deployment is mislukt' + c + (s.ended_at ? ', ' + s.ended_at : '') + '. De oorzaak staat in de uitvoer hieronder.']; }
        if (s.status === 'OK') { return ['success', 'De laatste deployment is gelukt' + c + (s.ended_at ? ', ' + s.ended_at : '')]; }
        return ['info', 'Status van de laatste deployment: ' + (s.status || 'onbekend')];
    }
    function volg() {
        fetch('/deploy_status.php?format=json', { cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (s) {
                var t = statusTekst(s);
                toon(t[0], t[1]);
                bezig = s.status === 'RUNNING';
                return laadLog().then(function () {
                    if (bezig) { setTimeout(volg, 3000); }
                    else if (knop) { knop.disabled = false; }
                });
            })
            .catch(function () { setTimeout(volg, 3000); });
    }
    // Meteen bij het openen: hoe de laatste deployment afliep, met zijn uitvoer.
    volg();
    if (!knop) { return; }
    knop.addEventListener('click', async function () {
        var ok = await libConfirm('Nu een deployment starten? De site wordt aan het eind herstart.', {
            title: 'Deployment forceren', confirmText: 'Starten', cancelText: 'Annuleren'
        });
        if (!ok) { return; }
        knop.disabled = true;
        var body = new URLSearchParams({ action: 'run' });
        if (document.getElementById('forcerefresh').checked) { body.set('forcerefresh', 'Y'); }
        if (document.getElementById('nocomposer').checked) { body.set('nocomposer', 'Y'); }
        fetch(location.pathname, { method: 'POST', body: body })
            .then(function (r) {
                return r.text().then(function (tekst) {
                    try { return JSON.parse(tekst); }
                    catch (e) { throw new Error('HTTP ' + r.status + ', geen leesbaar antwoord: ' + tekst.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200)); }
                });
            })
            .then(function (a) {
                if (a.success) { toon('info', 'Deployment gestart.'); bezig = true; setTimeout(volg, 3000); }
                else { toon('error', 'Starten mislukt: ' + (a.error || 'onbekende reden')); knop.disabled = false; }
            })
            .catch(function (e) { toon('error', 'Starten mislukt: ' + (e && e.message ? e.message : 'geen verbinding')); knop.disabled = false; });
    });
});
</script>
