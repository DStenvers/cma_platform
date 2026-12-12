<?php
/**
 * CMA Index Creation Tool
 *
 * Maakt performance-indexen aan via ODBC/Access DDL (CREATE INDEX werkt gewoon via de Access ODBC-driver, anders dan "compact & repair").
 * Elke index is een eigen regel met een eigen knop; wat er al staat wordt niet voorgesteld.
 *
 * Twee bronnen van indexen:
 *   - CMA-standaard: de tabellen van het CMA zelf (users: inloggen en groepen; data: het auditlog tblCMAMonitoring).
 *   - Voorstellen: uit de performance-log, de traagste formulieren en tabellen van deze site, met per formulier de kolommen die een index waard zijn
 *     (verwijzingen, de sorteerkolom van de lijst, de snelzoekvelden).
 *
 * Of een index al bestaat leest Cma\Services\IndexAdvisor uit de database zelf (ADOX via 32-bit PowerShell; Access toont indexen niet via ODBC). Lukt dat niet,
 * dan staat de status op "onbekend" en meldt de knop na afloop of de index er al was.
 *
 * De verouderde repository-database wordt bewust niet aangeraakt: formulieren, menu's en rapporten staan in JSON.
 */

use App\Library\Request;
use App\Library\Response;
use Cma\ConfigLoader;
use Cma\JsonFormLoader;
use Cma\Services\IndexAdvisor;
use Cma\Services\PerformanceLogger;
use Cma\ToolbarHelper;

/**
 * De traagste formulieren, tabellen en endpoints uit de performance-log van de laatste 5 dagen, gesorteerd op totale tijd (top 15).
 * Lege 'agg' met enabled=true betekent: niets traags gevonden.
 *
 * @return array{enabled:bool, slowMs:int, agg:array<string,array{label:string,kind:string,count:int,total:float,max:float,dag:array<string,array{count:int,total:float}>}>}
 */
function cma_idx_slow_log(): array
{
    $SLOW_MS = 100;
    if (!PerformanceLogger::isEnabled()) {
        return ['enabled' => false, 'slowMs' => $SLOW_MS, 'agg' => []];
    }
    $agg = [];
    for ($d = 0; $d < 5; $d++) {
        $date = date('Y-m-d', strtotime("-{$d} days"));
        foreach (PerformanceLogger::readLogs($date, null, 20000) as $e) {
            $ms = (float) ($e['ms'] ?? 0);
            if ($ms < $SLOW_MS) {
                continue;
            }
            $type = $e['type'] ?? '';
            $key = null;
            $label = null;
            $kind = null;
            if ($type === 'query') {
                $sql = $e['ctx']['sql'] ?? '';
                if (preg_match('/\bfrom\s+\[?([a-z0-9_]+)\]?/i', $sql, $m)) {
                    $kind = 'Tabel';
                    $label = $m[1];
                    $key = 'q:' . strtolower($m[1]);
                }
            } elseif ($type === 'api' || $type === 'fetch') {
                $url = $e['url'] ?? ($e['ctx']['url'] ?? '');
                if ($url !== '' && preg_match('/[?&]form=([a-z0-9_]+)/i', $url, $m)) {
                    $kind = 'Formulier';
                    $label = $m[1];
                    $key = 'f:' . strtolower($m[1]);
                } elseif (!empty($e['name'])) {
                    $kind = 'Endpoint';
                    $label = $e['name'];
                    $key = 'a:' . strtolower($e['name']);
                }
            }
            if ($key === null) {
                continue;
            }
            if (!isset($agg[$key])) {
                $agg[$key] = ['label' => $label, 'kind' => $kind, 'count' => 0, 'total' => 0.0, 'max' => 0.0];
            }
            $agg[$key]['count']++;
            $agg[$key]['total'] += $ms;
            $agg[$key]['max'] = max($agg[$key]['max'], $ms);
            // Per dag, voor de vergelijking voor en na het aanmaken van een index.
            $agg[$key]['dag'][$date]['count'] = ($agg[$key]['dag'][$date]['count'] ?? 0) + 1;
            $agg[$key]['dag'][$date]['total'] = ($agg[$key]['dag'][$date]['total'] ?? 0.0) + $ms;
        }
    }
    uasort($agg, static fn($a, $b) => $b['total'] <=> $a['total']);
    return ['enabled' => true, 'slowMs' => $SLOW_MS, 'agg' => array_slice($agg, 0, 15, true)];
}

/**
 * De tabel achter een meting: bij een formulier de tabel uit de formulierdefinitie, bij een query de tabel zelf. Null bij een endpoint, een formulier op een
 * JSON-bestand of een tabel die we niet kunnen vinden.
 *
 * @return array{db:string, table:string, def:?array}|null
 */
function cma_idx_tabel_van(array $rij): ?array
{
    if ($rij['kind'] === 'Endpoint') {
        return null;
    }
    $def = null;
    $db = '';
    if ($rij['kind'] === 'Formulier') {
        $def = JsonFormLoader::loadFormDefinition((string) $rij['label']);
        if (!is_array($def) || empty($def['table']) || !empty($def['configFile'])) {
            return null;   // geen formulier, of een formulier op een JSON-bestand: geen tabel om te indexeren
        }
        $table = (string) $def['table'];
        $db = (string) ($def['database'] ?? 'data');
        if (ctype_digit($db)) {
            $db = (string) (ConfigLoader::getDatabase((int) $db)['name'] ?? 'data');
        }
    } else {
        $table = (string) $rij['label'];
        foreach (['data', 'users'] as $kandidaat) {
            if (IndexAdvisor::tableExists($kandidaat, $table)) {
                $db = $kandidaat;
                break;
            }
        }
    }
    return $db === '' || !IndexAdvisor::validIdent($table) ? null : ['db' => $db, 'table' => $table, 'def' => $def];
}

/**
 * De metingen per tabel: alle formulieren en queries die dezelfde tabel raken worden opgeteld. Zo krijgt ook een CMA-standaard index (die bij geen enkel
 * formulier hoort) de meting van zijn tabel.
 *
 * @return array{tabel:array<string,array>, perMeting:array<string,string>} tabel op sleutel "db|tabel" (kleine letters); perMeting: meting-sleutel => tabel-sleutel
 */
function cma_idx_tabelmetingen(array $agg): array
{
    $tabel = [];
    $perMeting = [];
    foreach ($agg as $metKey => $rij) {
        $t = cma_idx_tabel_van($rij);
        if ($t === null) {
            continue;
        }
        $sleutel = strtolower($t['db'] . '|' . $t['table']);
        $perMeting[(string) $metKey] = $sleutel;
        $m = &$tabel[$sleutel];
        $m ??= ['label' => [], 'count' => 0, 'total' => 0.0, 'max' => 0.0, 'dag' => []];
        $m['label'][] = (string) $rij['label'];
        $m['count'] += $rij['count'];
        $m['total'] += $rij['total'];
        $m['max'] = max($m['max'], $rij['max']);
        foreach ($rij['dag'] ?? [] as $dag => $d) {
            $m['dag'][$dag]['count'] = ($m['dag'][$dag]['count'] ?? 0) + $d['count'];
            $m['dag'][$dag]['total'] = ($m['dag'][$dag]['total'] ?? 0.0) + $d['total'];
        }
        unset($m);
    }
    foreach ($tabel as &$m) {
        $m['label'] = implode(', ', array_unique($m['label']));
    }
    unset($m);
    return ['tabel' => $tabel, 'perMeting' => $perMeting];
}

/**
 * Per traag formulier of traag-bevraagde tabel de kolommen die een index waard zijn, als indexdefinities.
 *
 * @return array<string, array{db:string, table:string, name:string, columns:list<string>, bron:string, reden:string, metKey:string}> op sleutel "db|indexnaam"
 */
function cma_idx_voorstellen(array $agg): array
{
    $uit = [];
    foreach ($agg as $metKey => $rij) {
        $t = cma_idx_tabel_van($rij);
        if ($t === null) {
            continue;
        }
        foreach (IndexAdvisor::candidates(IndexAdvisor::columns($t['db'], $t['table']), $t['def']) as $c) {
            $naam = IndexAdvisor::indexName($t['table'], [$c['column']]);
            $uit[$t['db'] . '|' . $naam] ??= [
                'db' => $t['db'], 'table' => $t['table'], 'name' => $naam, 'columns' => [$c['column']],
                'bron' => (string) $rij['label'], 'reden' => $c['reden'], 'metKey' => (string) $metKey,
            ];
        }
    }
    return $uit;
}

/** Het logboek van de indexen die met deze tool zijn aangemaakt, met de meting van toen. Staat in data/ omdat het per omgeving verschilt. */
function cma_idx_log_pad(): string
{
    return dirname(__DIR__, 2) . '/data/index_log.json';
}

/** @return array<string, array<string,mixed>> op sleutel "db|indexnaam" */
function cma_idx_log_lezen(): array
{
    $json = is_file(cma_idx_log_pad()) ? json_decode((string) @file_get_contents(cma_idx_log_pad()), true) : null;
    return is_array($json) ? $json : [];
}

function cma_idx_log_schrijven(array $log): void
{
    @file_put_contents(cma_idx_log_pad(), json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
}

/** De meting van een formulier of tabel over het hele venster van 5 dagen: aantal trage calls per dag, gemiddelde en totale tijd. */
function cma_idx_meting(?array $rij): ?array
{
    if ($rij === null || $rij['count'] < 1) {
        return null;
    }
    return ['perDag' => $rij['count'] / 5, 'gem' => $rij['total'] / $rij['count'], 'totaal' => $rij['total'], 'count' => $rij['count']];
}

/** De meting vanaf de dag ná het aanmaken (de aanmaakdag zelf is half voor, half na); null zolang er nog geen volle dag is. */
function cma_idx_na(?array $rij, string $aangemaakt): ?array
{
    $dagen = (int) floor((strtotime(date('Y-m-d')) - strtotime(substr($aangemaakt, 0, 10))) / 86400);
    if ($dagen < 1) {
        return null;
    }
    $count = 0;
    $total = 0.0;
    foreach ($rij['dag'] ?? [] as $dag => $d) {
        if ($dag > substr($aangemaakt, 0, 10)) {
            $count += $d['count'];
            $total += $d['total'];
        }
    }
    return ['dagen' => $dagen, 'perDag' => $count / $dagen, 'gem' => $count > 0 ? $total / $count : 0.0, 'count' => $count];
}

/** Het effect van een aangemaakte index: de meting voor het aanmaken naast die erna. */
function cma_idx_effect(array $log, ?array $rij): string
{
    $voor = $log['voor'] ?? null;
    $tekst = $voor
        ? 'Voor: ' . number_format($voor['perDag'], 1, ',', '.') . ' trage calls per dag, gem. ' . number_format($voor['gem'], 0, ',', '.') . ' ms'
        : 'Voor: geen trage calls gemeten';
    $na = cma_idx_na($rij, (string) ($log['aangemaakt'] ?? date('Y-m-d H:i:s')));
    $tekst .= '<br>' . ($na === null
        ? '<span class="text-muted">Na: nog geen volle dag gemeten</span>'
        : 'Na: ' . number_format($na['perDag'], 1, ',', '.') . ' per dag' . ($na['count'] > 0 ? ', gem. ' . number_format($na['gem'], 0, ',', '.') . ' ms' : '')
          . ' <span class="text-muted">(' . $na['dagen'] . ' dag' . ($na['dagen'] === 1 ? '' : 'en') . ')</span>');
    return $tekst;
}

/** De meting bij een index: een formulier-meting (sleutel uit de log) of de optelsom van een tabel (sleutel "tabel:db|tabel"). */
function cma_idx_meting_van(string $metKey, array $agg, array $tabelMet): ?array
{
    if (str_starts_with($metKey, 'tabel:')) {
        return $tabelMet[substr($metKey, 6)] ?? null;
    }
    return $agg[$metKey] ?? null;
}

/**
 * Alle indexen in één lijst, met de meting erbij: de CMA-standaard indexen, de voorstellen uit de performance-log en wat met deze tool is aangemaakt.
 * Bovenaan wat nog actie vraagt, daarna wat met deze tool is aangemaakt (met het effect), onderaan wat er al is; binnen elke groep op impact (totale tijd).
 * Een voorgestelde index die er al is wordt niet getoond, tenzij hij met deze tool is aangemaakt.
 *
 * @return array<string,array> op sleutel "db|indexnaam": de indexgegevens, 'log' (uit het logboek of null), 'meting' (of null) en 'groep' (0, 1 of 2)
 */
function cma_idx_samenvoegen(array $standaard, array $voorstellen, array $agg, array $tabelMet, array $log, array $resultaten): array
{
    $alle = $standaard;
    foreach ($voorstellen as $key => $idx) {
        $alle[$key] ??= $idx;
    }
    foreach ($log as $key => $l) {
        $alle[$key] ??= ['db' => $l['db'], 'table' => $l['table'], 'name' => $l['name'], 'columns' => $l['columns'], 'bron' => $l['bron'] ?? '',
            'reden' => $l['reden'] ?? '', 'metKey' => $l['metKey'] ?? ''];
    }
    $rijen = [];
    foreach ($alle as $key => $idx) {
        $s = IndexAdvisor::indexStatus($idx['db'], $idx['table'], $idx['name'], $idx['columns']);
        $open = in_array($s['status'], ['ontbreekt', 'onbekend'], true);
        $metingKey = (string) ($idx['metKey'] ?? '');
        if (!isset($standaard[$key]) && !$open && !isset($log[$key]) && !isset($resultaten[$key])) {
            continue;   // een voorstel dat er al is
        }
        $meting = cma_idx_meting_van($metingKey, $agg, $tabelMet);
        if (isset($standaard[$key]) && $idx['bron'] === '' && $meting !== null) {
            $idx['bron'] = (string) ($meting['label'] ?? '');
        }
        $rijen[$key] = $idx + ['log' => $log[$key] ?? null, 'meting' => $meting, 'groep' => $open && !isset($resultaten[$key]) ? 0 : (isset($log[$key]) || isset($resultaten[$key]) ? 1 : 2)];
    }
    uasort($rijen, static fn($a, $b) => [$a['groep'], -($a['meting']['total'] ?? 0)] <=> [$b['groep'], -($b['meting']['total'] ?? 0)]);
    return $rijen;
}

/** De gecombineerde lijst: wat er traag is, welke index erbij hoort, de status, het effect en de knop. */
function cma_idx_render_gecombineerd(array $rijen, array $resultaten): void
{
    echo '<lib-table><table class="listtable"><thead><tr>';
    echo '<th>Formulier / tabel</th><th>Index</th>';
    echo '<th data-type="number">Calls</th><th data-type="number">Gem.</th><th data-type="number">Totaal</th>';
    echo '<th>Status</th><th>Effect</th><th data-no-filter>Actie</th></tr></thead><tbody>';
    foreach ($rijen as $key => $idx) {
        [$status, $knop] = cma_idx_statustekst($idx);
        $m = $idx['meting'];
        echo '<tr><td>' . htmlspecialchars((string) $idx['bron']) . '<br><span class="text-muted">' . htmlspecialchars($idx['table']) . '</span></td>';
        echo '<td><span class="cma-tool__strong">' . htmlspecialchars(implode(', ', $idx['columns'])) . '</span><br><span class="text-muted">' . htmlspecialchars((string) $idx['reden']) . '</span></td>';
        if ($m !== null) {
            echo '<td data-sort-value="' . $m['count'] . '">' . $m['count'] . '</td>';
            echo '<td data-sort-value="' . (int) round($m['total'] / max(1, $m['count'])) . '">' . number_format($m['total'] / max(1, $m['count']), 0, ',', '.') . ' ms</td>';
            echo '<td data-sort-value="' . (int) round($m['total']) . '">' . number_format($m['total'] / 1000, 1, ',', '.') . ' s</td>';
        } else {
            echo '<td data-sort-value="0">-</td><td data-sort-value="0">-</td><td data-sort-value="0">-</td>';
        }
        echo '<td>' . (isset($resultaten[$key]) ? cma_idx_resultaat($resultaten[$key]) : ($idx['log'] ? '<span class="tool-status-ok"><span class="cma-tool__strong">Aangemaakt</span></span> ' . htmlspecialchars(substr((string) $idx['log']['aangemaakt'], 0, 10)) : $status)) . '</td>';
        echo '<td>' . ($idx['log'] ? cma_idx_effect($idx['log'], $m) : '<span class="text-muted">-</span>') . '</td><td>';
        if ($knop && !isset($resultaten[$key])) {
            echo '<button type="submit" form="idxForm" name="idx" value="' . htmlspecialchars($key) . '" class="btn btn-primary btn-rij" title="CREATE INDEX op '
                . htmlspecialchars($idx['table'] . ' (' . implode(', ', $idx['columns']) . ')') . '"><span class="lnr lnr-plus-circle"></span> Aanmaken</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></lib-table>';
}

/** De uitkomst van een actie als tekst met kleur. */
function cma_idx_resultaat(array $r): string
{
    return match ($r['status']) {
        'created' => '<span class="tool-status-ok"><span class="cma-tool__strong">Aangemaakt</span></span>',
        'exists'  => '<span class="tool-status-ok">Bestond al</span>',
        'missing' => '<span class="tool-status-waarsch">Tabel niet aanwezig</span>',
        default   => '<span class="tool-status-fout">' . htmlspecialchars($r['message']) . '</span>',
    };
}

/** De status van een index als tekst, en of er een knop bij hoort. @return array{0:string,1:bool} */
function cma_idx_statustekst(array $idx): array
{
    if (!IndexAdvisor::tableExists($idx['db'], $idx['table'])) {
        return ['<span class="text-muted">Tabel niet aanwezig</span>', false];
    }
    $s = IndexAdvisor::indexStatus($idx['db'], $idx['table'], $idx['name'], $idx['columns']);
    return match ($s['status']) {
        'aanwezig' => ['<span class="tool-status-ok"><span class="cma-tool__strong">Aanwezig</span></span>', false],
        'gedekt'   => ['<span class="tool-status-ok">Gedekt door <code>' . htmlspecialchars($s['naam']) . '</code></span>', false],
        'ontbreekt' => ['<span class="tool-status-waarsch"><span class="cma-tool__strong">Ontbreekt</span></span>', true],
        default    => ['<span class="text-muted">Onbekend</span>', true],
    };
}

/** Eén lijst met indexen: database, tabel, kolommen, status en een knop per regel. */
function cma_idx_render_lijst(array $indexen, array $resultaten, bool $metBron): void
{
    echo '<lib-table><table class="listtable"><thead><tr>';
    echo '<th>Database</th><th>Tabel</th><th>Kolommen</th><th>Index</th>';
    if ($metBron) {
        echo '<th>Formulier</th><th>Reden</th>';
    }
    echo '<th>Status</th><th data-no-filter>Actie</th></tr></thead><tbody>';
    foreach ($indexen as $key => $idx) {
        [$status, $knop] = cma_idx_statustekst($idx);
        echo '<tr><td>' . htmlspecialchars($idx['db']) . '</td><td>' . htmlspecialchars($idx['table']) . '</td>';
        echo '<td>' . htmlspecialchars(implode(', ', $idx['columns'])) . '</td><td><code>' . htmlspecialchars($idx['name']) . '</code></td>';
        if ($metBron) {
            echo '<td>' . htmlspecialchars($idx['bron'] ?? '') . '</td><td>' . htmlspecialchars($idx['reden'] ?? '') . '</td>';
        }
        echo '<td>' . (isset($resultaten[$key]) ? cma_idx_resultaat($resultaten[$key]) : $status) . '</td><td>';
        if ($knop && !isset($resultaten[$key])) {
            echo '<button type="submit" form="idxForm" name="idx" value="' . htmlspecialchars($key) . '" class="btn btn-primary btn-rij" title="CREATE INDEX op '
                . htmlspecialchars($idx['table'] . ' (' . implode(', ', $idx['columns']) . ')') . '"><span class="lnr lnr-plus-circle"></span> Aanmaken</button>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></lib-table>';
}

require_once __DIR__ . '/../bootstrap.inc';

Response::noCache();

// De pagina komt meteen met een spinner; de inhoud (indexen uitlezen, performance-log doorlopen) duurt enkele seconden en wordt daarna opgehaald met ?ajax=1.
// Een knop in de lijst post naar deze pagina: de schil geeft die post dan door aan de ophaalactie.
if (Request::query('ajax', '') !== '1') {
    cma_html_header('Indexen aanmaken');
    echo '<BODY class="contentbody tools tool-create-indexes">';
    ToolbarHelper::report('Indexen aanmaken', false, false, false, false, 'Indexen aanmaken om het systeem sneller te maken');
    echo '<div id="c" class="tools">';
    echo '<lib-loader id="idx-loader" delay="0" size="large" text="Indexen en metingen laden..." active></lib-loader>';
    $post = array_intersect_key($_POST, ['action' => 1, 'idx' => 1]);
    echo '<script>
(function () {
    var c = document.getElementById("c");
    var post = ' . json_encode($post === [] ? null : $post, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';
    var opties = { credentials: "same-origin", cache: "no-store" };
    if (post) {
        opties.method = "POST";
        opties.headers = { "Content-Type": "application/x-www-form-urlencoded" };
        opties.body = new URLSearchParams(post).toString();
    }
    function klaar() {
        var l = document.getElementById("idx-loader");
        if (l) { if (l.hide) { l.hide(); } l.remove(); }
    }
    fetch("tools_create_indexes.php?ajax=1", opties)
        .then(function (r) { if (!r.ok) { throw new Error("HTTP " + r.status); } return r.text(); })
        .then(function (html) { klaar(); c.insertAdjacentHTML("beforeend", html); })
        .catch(function (e) {
            klaar();
            c.insertAdjacentHTML("beforeend", \'<lib-message type="error">Laden mislukt: \' + (e && e.message ? e.message : "onbekende fout") + "</lib-message>");
        });
})();
</script>';
    echo '</div></BODY></HTML>';
    exit;
}
header('Content-Type: text/html; charset=utf-8');

// De CMA-standaard indexen. Alleen tabellen van het CMA zelf; tabellen van de site zelf staan hieronder als voorstel.
$standaard = [];
$definities = [
    'users' => [
        ['tblUsers', ['userLogin']],
        ['tblGroups', ['grpName']],
        ['tblGroupMembers', ['fkGroup']],
        ['tblGroupMembers', ['fkUser']],
        ['tblUserDataNotifications', ['fkUser']],
        ['tblUserDataNotifications', ['fkStore']],
    ],
    // Het auditlog groeit tot tienduizenden regels en elke dashboardquery filtert en sorteert op datestamp; Actie en Username versnellen de GROUP BY's.
    'data' => [
        ['tblCMAMonitoring', ['datestamp']],
        ['tblCMAMonitoring', ['Actie']],
        ['tblCMAMonitoring', ['Username']],
    ],
];
foreach ($definities as $db => $lijst) {
    foreach ($lijst as [$table, $kolommen]) {
        $naam = IndexAdvisor::indexName($table, $kolommen);
        $standaard[$db . '|' . $naam] = ['db' => $db, 'table' => $table, 'name' => $naam, 'columns' => $kolommen];
    }
}

$slow = cma_idx_slow_log();
$voorstellen = $slow['agg'] !== [] ? cma_idx_voorstellen($slow['agg']) : [];
$tm = cma_idx_tabelmetingen($slow['agg']);
foreach ($standaard as $key => &$idx) {
    $idx += ['bron' => '', 'reden' => 'CMA-standaard', 'metKey' => 'tabel:' . strtolower($idx['db'] . '|' . $idx['table'])];
}
unset($idx);

// Acties: één index (de knop in de lijst) of alle standaard-indexen. De index komt altijd uit de lijsten hierboven, nooit uit het formulier.
$resultaten = [];
$actie = Request::post('action', '');
if ($actie === 'create_one') {
    $key = (string) Request::post('idx', '');
    $idx = $standaard[$key] ?? $voorstellen[$key] ?? null;
    if ($idx === null) {
        echo '<lib-message type="error">Onbekende index.</lib-message>';
    } else {
        $r = IndexAdvisor::create($idx['db'], $idx);
        $resultaten[$key] = $r;
        if ($r['status'] === 'created') {
            // Vastleggen met de meting van nu, zodat het effect later te zien is. De regel blijft in de lijst staan.
            $logboek = cma_idx_log_lezen();
            $logboek[$key] = ['db' => $idx['db'], 'table' => $idx['table'], 'name' => $idx['name'], 'columns' => $idx['columns'], 'bron' => $idx['bron'],
                'reden' => $idx['reden'], 'metKey' => $idx['metKey'], 'aangemaakt' => date('Y-m-d H:i:s'),
                'voor' => cma_idx_meting(cma_idx_meting_van((string) $idx['metKey'], $slow['agg'], $tm['tabel']))];
            cma_idx_log_schrijven($logboek);
        }
        $type = ['created' => 'success', 'exists' => 'info', 'missing' => 'warning'][$r['status']] ?? 'error';
        echo '<lib-message type="' . $type . '" closable><span class="cma-tool__strong">' . htmlspecialchars($idx['name']) . '</span>: '
            . htmlspecialchars($r['message']) . '</lib-message>';
    }
} elseif ($actie === 'create') {
    $teller = ['created' => 0, 'exists' => 0, 'missing' => 0, 'error' => 0];
    $logboek = cma_idx_log_lezen();
    foreach ($standaard as $key => $idx) {
        $r = IndexAdvisor::create($idx['db'], $idx);
        $resultaten[$key] = $r;
        $teller[$r['status']]++;
        if ($r['status'] === 'created') {
            $logboek[$key] = ['db' => $idx['db'], 'table' => $idx['table'], 'name' => $idx['name'], 'columns' => $idx['columns'], 'bron' => $idx['bron'],
                'reden' => $idx['reden'], 'metKey' => $idx['metKey'], 'aangemaakt' => date('Y-m-d H:i:s'),
                'voor' => cma_idx_meting(cma_idx_meting_van((string) $idx['metKey'], $slow['agg'], $tm['tabel']))];
        }
    }
    cma_idx_log_schrijven($logboek);
    echo '<lib-message type="' . ($teller['error'] > 0 ? 'warning' : 'success') . '" closable>' . $teller['created'] . ' aangemaakt, ' . $teller['exists'] . ' bestonden al, '
        . $teller['missing'] . ' tabel(len) niet aanwezig' . ($teller['error'] > 0 ? ', ' . $teller['error'] . ' mislukt' : '') . '.</lib-message>';
}

echo '<form id="idxForm" method="post"><input type="hidden" name="action" value="create_one"></form>';

// ---- Eén lijst: indexen met hun performance-meting ------------------------------------------------------------------
echo '<h2 style="margin:.5rem 0;">Indexen</h2>';
if (IndexAdvisor::existingIndexes('users') === null) {
    echo '<lib-message type="info" compact>Of een index al bestaat kan hier niet worden uitgelezen (32-bit PowerShell ontbreekt of mag niet draaien). '
        . 'De knop meldt na afloop of de index er al was.</lib-message>';
}
if (!$slow['enabled']) {
    echo '<lib-message type="info" compact>De <span class="cma-tool__strong">performance-log staat uit</span>, dus er zijn geen metingen en geen voorstellen voor tabellen van deze site. '
        . 'Zet hem aan (<code>PERF_LOG_ENABLED=true</code> in <code>.env</code>, of via de systeeminstellingen) en laat de site een tijdje draaien.</lib-message>';
} elseif ($slow['agg'] === []) {
    echo '<lib-message type="success" compact>Geen trage calls (&ge; ' . $slow['slowMs'] . ' ms) in de performance-log van de afgelopen dagen: niets te optimaliseren.</lib-message>';
}
echo '<p style="margin:.5rem 0;">CMA-standaard indexen en voorstellen uit de performance-log (laatste 5 dagen, &ge; ' . $slow['slowMs'] . ' ms), elk met de meting van zijn tabel: '
   . 'het aantal trage calls, de gemiddelde en de totale tijd. De voorstellen zijn verwijzingen naar andere tabellen, de sorteerkolom van de lijst en de snelzoekvelden. '
   . 'Bovenaan staat wat nog actie vraagt, gesorteerd op impact; die impact hoort bij de hele tabel, niet bij één kolom. '
   . 'Aangemaakte indexen blijven staan, met de meting van voor en na.</p>';
$rijen = cma_idx_samenvoegen($standaard, $voorstellen, $slow['agg'], $tm['tabel'], cma_idx_log_lezen(), $resultaten);
cma_idx_render_gecombineerd($rijen, $resultaten);
// De knop voor alle standaard-indexen alleen als er er nog een ontbreekt (of de status onbekend is): anders valt er niets te doen.
$standaardOpen = 0;
foreach ($rijen as $key => $r) {
    if (isset($standaard[$key]) && $r['groep'] === 0) {
        $standaardOpen++;
    }
}
if ($standaardOpen > 0) {
    echo '<form method="post" style="margin:.75rem 0 1.5rem;"><input type="hidden" name="action" value="create">'
       . '<button type="submit" class="btn btn-primary"><span class="lnr lnr-plus-circle"></span> Alle standaard-indexen aanmaken</button> '
       . '<span class="text-muted">Indexen die er al zijn worden overgeslagen.</span></form>';
}

// ---- Metingen die bij geen enkele getoonde tabel horen ------------------------------------------------------------
$getoond = [];
foreach ($rijen as $r) {
    $getoond[strtolower($r['db'] . '|' . $r['table'])] = true;
}
$overig = [];
foreach ($slow['agg'] as $sleutel => $rij) {
    $tabelSleutel = $tm['perMeting'][(string) $sleutel] ?? null;
    if ($tabelSleutel === null || !isset($getoond[$tabelSleutel])) {
        $overig[] = $rij;
    }
}
if ($overig !== []) {
    echo '<h3 style="margin:1.25rem 0 .5rem;">Overige metingen</h3>';
    echo '<p class="text-muted" style="margin:0 0 .5rem;">Endpoints (init, tree, save, ...) horen niet bij één tabel, en voor sommige formulieren is geen index voorgesteld.</p>';
    echo '<lib-table><table class="listtable"><thead><tr><th>Soort</th><th>Formulier / tabel</th><th data-type="number">Trage calls</th>'
       . '<th data-type="number">Gemiddeld</th><th data-type="number">Max</th></tr></thead><tbody>';
    foreach ($overig as $rij) {
        $gem = $rij['count'] > 0 ? $rij['total'] / $rij['count'] : 0;
        echo '<tr><td>' . htmlspecialchars($rij['kind']) . '</td><td>' . htmlspecialchars($rij['label']) . '</td><td>' . $rij['count'] . '</td><td>'
           . number_format($gem, 0, ',', '.') . ' ms</td><td>' . number_format($rij['max'], 0, ',', '.') . ' ms</td></tr>';
    }
    echo '</tbody></table></lib-table>';
    echo '<p class="text-muted" style="margin:.5rem 0 1rem;">De metingen komen uit de API-calls per formulier; query-niveau logging (met exacte tabel en kolommen) staat nog niet aan.</p>';
}

