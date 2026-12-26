<?php
/**
 * Cache — wat er in de cache staat en hoe de caches ervoor staan. Alleen beheerders.
 *
 * Toont de cache van de site (de gekozen achterkant en waarom), de inhoud per soort (App\Library\Cache::inventaris()), APCu
 * (Cache::apcuSoorten(): de inhoud van het php-proces dat deze pagina toont) en OPcache met de instellingen die bepalen of legen
 * werkt. Per soort legen (Cache::legenSoort()) en verlopen items opruimen (Cache::verlopenOpruimen()) gaan via een POST naar dit
 * bestand; alles in één keer legen doet Cache leegmaken (tools_clearcache.php).
 */

use App\Library\Cache;
use App\Library\Date;
use App\Library\Server;
use App\Library\Settings;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';
define('CMA_JS_PROFILE', 'light');

if (!SecurityHelper::isAdmin()) {
    http_response_code(403);
    echo 'Toegang geweigerd — alleen beheerders.';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $invoer = json_decode((string) file_get_contents('php://input'), true) ?: [];
    try {
        if (($invoer['actie'] ?? '') === 'verlopen') {
            $n = Cache::verlopenOpruimen();
            echo json_encode(['success' => true, 'melding' => $n === 1 ? '1 verlopen item opgeruimd' : "$n verlopen items opgeruimd"]);
        } elseif (($invoer['actie'] ?? '') === 'legen' && is_string($invoer['soort'] ?? null)) {
            $n = Cache::legenSoort($invoer['soort']);
            echo json_encode(['success' => true, 'melding' => ($n === 1 ? '1 item' : "$n items") . ' geleegd']);
        } else {
            http_response_code(400);
            echo json_encode(['success' => false, 'melding' => 'Onbekende actie']);
        }
    } catch (\InvalidArgumentException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'melding' => $e->getMessage()]);
    }
    exit;
}

$grootte = static function (int $b): string {
    return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : ($b >= 1024 ? number_format($b / 1024, 0, ',', '.') . ' kB' : $b . ' B');
};
$moment = static fn(?int $t): string => $t === null ? '' : Date::displayDate($t, true);
$legenKnop = static fn(string $id, string $naam): string => '<button type="button" class="btn cache-legen" data-tooltip="Legen" aria-label="Legen" data-soort="'
    . Server::htmlEncode($id) . '" data-naam="' . Server::htmlEncode($naam) . '"><span class="lnr lnr-trash"></span></button>';

$status = Cache::getStatus();
$inv = Cache::inventaris();
$opcache = function_exists('opcache_get_status') ? (@opcache_get_status(false) ?: null) : null;
$apcuAan = function_exists('apcu_enabled') && apcu_enabled();

cma_html_header('Cache');
echo '<body class="contentbody tools tool-cache">';
ob_start();
ToolbarHelper::button('tools_clearcache.php', 'lnr-eraser', true, 'Cache leegmaken', 'Alle caches in één keer legen');
$knoppen = ob_get_clean();
ToolbarHelper::tool('Cache', 'Wat er in de cache staat', $knoppen);
echo '<div id="c" class="tools">';

// ==================== WAARSCHUWINGEN ====================
if (!$opcache || empty($opcache['opcache_enabled'])) {
    echo '<lib-message class="cache-melding" type="warning" closable="false">';
    echo '<span class="cma-tool__strong">OPcache staat uit.</span> PHP compileert elk script bij elk verzoek opnieuw; pagina\'s worden daar 5 tot 10 keer trager van. ';
    echo 'In php.ini:<code class="cache-opdracht">zend_extension=opcache<br>opcache.enable=1<br>opcache.enable_cli=1<br>opcache.memory_consumption=128<br>'
        . 'opcache.interned_strings_buffer=8<br>opcache.max_accelerated_files=10000<br>opcache.validate_timestamps=1<br>opcache.revalidate_freq=2</code>';
    echo 'Herstart daarna IIS of PHP-FPM.</lib-message>';
}
if (($status['backend'] ?? '') === 'apcu') {
    echo '<lib-message class="cache-melding" type="warning" closable="false">';
    echo '<span class="cma-tool__strong">De cache staat in APCu.</span> APCu is per php-proces: elk proces van de webserver bouwt een eigen cache op en '
        . 'een wijziging in het ene proces ziet het andere niet. Zet <code>CACHE_BACKEND=file</code> (of redis) voor een cache die alle processen delen.';
    echo '</lib-message>';
}

// ==================== DE CACHE VAN DE SITE ====================
$uitleg = [
    'file' => 'Bestanden in de cachemap, gedeeld door alle php-processen.',
    'apcu' => 'Het geheugen van één php-proces; elk proces heeft een eigen cache.',
    'redis' => 'Een Redis-server, gedeeld door alle php-processen.',
    'none' => 'De cache staat uit.',
];
$backend = (string) ($status['backend'] ?? 'none');
$keuze = (string) Settings::get('cache_backend');
echo '<h3>Cache van de site</h3>';
echo '<table class="tools-table cache-stand"><tbody>';
echo '<tr><th>Achterkant</th><td><span class="cma-tool__strong">' . Server::htmlEncode($backend) . '</span> — ' . Server::htmlEncode($uitleg[$backend] ?? '') . '</td></tr>';
echo '<tr><th>Instelling</th><td><code>CACHE_BACKEND=' . Server::htmlEncode($keuze) . '</code>'
    . ($keuze === 'auto' ? ' — kiest Redis als die bereikbaar is, anders APCu als die geladen is, anders bestanden' : '')
    . ($keuze === 'redis' && $backend === 'file' ? ' — Redis is niet bereikbaar, dus bestanden' : '') . '</td></tr>';
echo '<tr><th>Cachemap</th><td><code>' . Server::htmlEncode($inv['map']) . '</code></td></tr>';
echo '</tbody></table>';

// ==================== INHOUD ====================
$soortNaam = ['item' => 'Cache-item', 'bestand' => 'Bestand', 'map' => 'Map', 'los' => 'Los bestand'];
$verlopen = array_sum(array_map(static fn(array $s): int => str_starts_with($s['id'], 'item:') ? $s['verlopen'] : 0, $inv['soorten']));
echo '<h3>Inhoud</h3>';
if ($verlopen > 0 && $backend === 'file') {
    echo '<p><button type="button" class="btn btn-secondary" id="cacheVerlopen"><span class="lnr lnr-trash"></span> Verlopen opruimen (' . $verlopen . ')</button></p>';
}
if ($inv['afgekapt']) {
    echo '<lib-message class="cache-melding-krap" type="info" compact>Er staan meer cache-items dan er in één keer gelezen worden; de rest staat onder <span class="cma-tool__em">(niet gelezen)</span>.</lib-message>';
}
if ($inv['soorten'] === []) {
    echo '<p class="text-muted">De cachemap is leeg.</p>';
} else {
    echo '<lib-table resizable>';
    echo '<table><thead><tr><th>Soort</th><th>Naam</th><th data-type="number">Aantal</th><th data-type="number">Grootte</th><th data-type="number">Verlopen</th>'
        . '<th data-type="number">Oudste</th><th data-type="number">Nieuwste</th><th data-no-filter></th></tr></thead><tbody>';
    foreach ($inv['soorten'] as $s) {
        $soort = substr($s['id'], 0, (int) strpos($s['id'], ':'));
        echo '<tr>';
        echo '<td>' . Server::htmlEncode($soortNaam[$soort] ?? $soort) . '</td>';
        echo '<td><code>' . Server::htmlEncode($s['naam']) . '</code></td>';
        echo '<td>' . $s['aantal'] . '</td>';
        echo '<td data-sort-value="' . $s['bytes'] . '">' . $grootte($s['bytes']) . '</td>';
        echo '<td>' . ($s['verlopen'] ?: '') . '</td>';
        echo '<td data-sort-value="' . (int) $s['oudste'] . '">' . $moment($s['oudste']) . '</td>';
        echo '<td data-sort-value="' . (int) $s['nieuwste'] . '">' . $moment($s['nieuwste']) . '</td>';
        echo '<td>' . ($s['legen'] && $s['aantal'] > 0 ? $legenKnop($s['id'], $s['naam']) : '') . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></lib-table>';
}

// ==================== APCU ====================
echo '<h3>APCu</h3>';
if (!$apcuAan) {
    echo '<p class="text-muted">APCu is niet geladen. De site heeft het niet nodig (de cache staat in bestanden); het houdt alleen kleine geheugensteuntjes per proces bij.</p>';
} else {
    $info = @apcu_cache_info(true) ?: [];
    $sma = @apcu_sma_info(true) ?: [];
    $totaal = (int) (($sma['num_seg'] ?? 0) * ($sma['seg_size'] ?? 0));
    $treffers = (int) ($info['num_hits'] ?? 0);
    $missers = (int) ($info['num_misses'] ?? 0);
    echo '<p>' . (int) ($info['num_entries'] ?? 0) . ' items, ' . $grootte((int) ($info['mem_size'] ?? 0)) . ' van ' . $grootte($totaal) . ' gebruikt'
        . ($treffers + $missers > 0 ? ', ' . round($treffers / ($treffers + $missers) * 100) . '% treffers' : '')
        . (isset($info['start_time']) ? ', sinds ' . $moment((int) $info['start_time']) : '') . '. Dit is het geheugen van het php-proces dat deze pagina toont.</p>';
    $apcu = Cache::apcuSoorten();
    if ($apcu !== []) {
        echo '<lib-table>';
        echo '<table><thead><tr><th>Naam</th><th data-type="number">Aantal</th><th data-type="number">Grootte</th><th data-type="number">Nieuwste</th><th data-no-filter></th></tr></thead><tbody>';
        foreach ($apcu as $s) {
            echo '<tr><td><code>' . Server::htmlEncode($s['naam']) . '</code></td><td>' . $s['aantal'] . '</td><td data-sort-value="' . $s['bytes'] . '">' . $grootte($s['bytes'])
                . '</td><td data-sort-value="' . (int) $s['nieuwste'] . '">' . $moment($s['nieuwste']) . '</td><td>' . $legenKnop('apcu:' . $s['naam'], $s['naam']) . '</td></tr>';
        }
        echo '</tbody></table></lib-table>';
    }
}

// ==================== OPCACHE ====================
echo '<h3>OPcache</h3>';
if ($opcache && !empty($opcache['opcache_enabled'])) {
    $mem = $opcache['memory_usage'] ?? [];
    $st = $opcache['opcache_statistics'] ?? [];
    $totaal = (int) (($mem['used_memory'] ?? 0) + ($mem['free_memory'] ?? 0) + ($mem['wasted_memory'] ?? 0));
    echo '<p>' . (int) ($st['num_cached_scripts'] ?? 0) . ' scripts, ' . $grootte((int) ($mem['used_memory'] ?? 0)) . ' van ' . $grootte($totaal) . ' gebruikt, '
        . round((float) ($st['opcache_hit_rate'] ?? 0)) . '% treffers' . (!empty($opcache['cache_full']) ? ', <span class="cma-tool__strong">vol</span>' : '') . '.</p>';

    // De instellingen die bepalen of legen werkt en of gewijzigde bestanden worden opgepikt.
    $cfg = function_exists('opcache_get_configuration') ? (@opcache_get_configuration() ?: []) : [];
    $dir = $cfg['directives'] ?? [];
    $waarde = static fn(string $k) => array_key_exists($k, $dir) ? $dir[$k] : ini_get($k);
    $pad = static fn($p): string => strtolower(str_replace('\\', '/', (string) $p));
    $checks = [];
    $restrict = (string) $waarde('opcache.restrict_api');
    $geblokt = $restrict !== '' && strpos($pad(dirname(__DIR__) . '/tools/tools_clearcache.php'), $pad($restrict)) !== 0;
    $checks[] = ['opcache.restrict_api', $restrict !== '' ? $restrict : '(leeg)', $restrict === '' ? 'pass' : ($geblokt ? 'fail' : 'warn'),
        $restrict === '' ? 'Niet beperkt: Cache leegmaken mag OPcache verversen.'
            : ($geblokt ? 'Blokkeert het verversen van OPcache vanuit Cache leegmaken: het pad valt buiten de toegestane prefix. Haal de instelling weg of neem het CMA-pad erin op.'
                : 'Ingesteld, maar Cache leegmaken valt binnen de toegestane prefix.')];
    $fileCache = (string) $waarde('opcache.file_cache');
    $checks[] = ['opcache.file_cache', $fileCache !== '' ? $fileCache : '(uit)', $fileCache !== '' ? 'warn' : 'pass',
        $fileCache !== '' ? 'De bytecode staat ook op schijf: na een herstart vult OPcache zich daaruit weer.'
            : 'Geen schijfcache: een herstart maakt OPcache helemaal leeg.'];
    $validate = (int) $waarde('opcache.validate_timestamps');
    $freq = (int) $waarde('opcache.revalidate_freq');
    $checks[] = ['opcache.validate_timestamps', $validate ? '1 (revalidate_freq=' . $freq . ')' : '0', $validate ? 'pass' : 'fail',
        $validate ? 'Een gewijzigd bestand wordt na hoogstens ' . $freq . ' seconden vanzelf opgepikt (instelling Controle op gewijzigde PHP); een deploy en Cache leegmaken verversen het meteen.'
            : 'Uit: een gewijzigd .php-bestand wordt niet vanzelf opgepikt; alleen een deploy en Cache leegmaken verversen het.'];
    $cli = (int) $waarde('opcache.enable_cli');
    $checks[] = ['opcache.enable_cli', (string) $cli, $cli ? 'pass' : 'fail',
        $cli ? 'Aan voor de opdrachtregel: een reset daar raakt dezelfde cache.' : 'Uit voor de opdrachtregel: een reset met php raakt de cache van de webserver niet.'];
    echo '<table class="tools-table opcache-config"><tbody>';
    foreach ($checks as [$naam, $w, $uitslag, $tekst]) {
        [$cls, $teken] = ['fail' => ['fail', '✗'], 'warn' => ['pending', '⚠'], 'pass' => ['ok', '✓']][$uitslag];
        echo '<tr><td class="status ' . $cls . '">' . $teken . '</td><td><code>' . Server::htmlEncode($naam) . '</code> = ' . Server::htmlEncode((string) $w) . '</td><td>'
            . Server::htmlEncode($tekst) . '</td></tr>';
    }
    echo '</tbody></table>';
} elseif ($opcache && !empty($opcache['restart_pending'])) {
    echo '<lib-message type="warning" closable="false">OPcache staat uit: er wacht een herstart (na <code>opcache_reset()</code> of een vol geheugen), en die gaat pas door als geen enkel php-proces nog een verzoek afhandelt. Tot dan compileert elk verzoek alle PHP opnieuw. Een herstart van IIS helpt.</lib-message>';
}
?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    function stuur(body) {
        return fetch('tools_cache.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
            .then(function (r) { return r.json(); })
            .then(function (a) {
                if (a.success) { libToast.success(a.melding); setTimeout(function () { location.reload(); }, 600); return; }
                libToast.error(a.melding || 'Legen is mislukt');
            }, function () { libToast.error('Legen is mislukt: de server gaf geen antwoord'); });
    }
    document.querySelectorAll('.cache-legen').forEach(function (knop) {
        knop.addEventListener('click', async function () {
            if (!await libConfirm(knop.dataset.naam + ' legen?', { confirmText: 'Legen', cancelText: 'Annuleren', type: 'danger' })) { return; }
            knop.disabled = true;
            stuur({ actie: 'legen', soort: knop.dataset.soort });
        });
    });
    var verlopen = document.getElementById('cacheVerlopen');
    if (verlopen) {
        verlopen.addEventListener('click', function () { verlopen.disabled = true; stuur({ actie: 'verlopen' }); });
    }
});
</script>
</body>
</html>
