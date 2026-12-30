<?php
/**
 * Log Reader Tool
 *
 * Reads and displays various log files from the CMA application.
 * Supports PHP error logs, performance logs, and custom logs.
 */

use App\Library\Arr;
use App\Library\HackBlocker;
use App\Library\NotFoundLists;
use App\Library\Request;
use App\Library\Server;
use App\Library\Settings;
use App\Library\Cookie;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

// Gegevens die als JavaScript in de pagina gaan. Een melding uit een log kan ongeldige UTF-8 bevatten (dan gaf json_encode false en
// stond er "var x = ;": het hele script viel om en geen rij was meer aan te klikken) of de tekst </script> (die sloot het script af).
defined('LOGREADER_JSON_IN_SCRIPT') || define('LOGREADER_JSON_IN_SCRIPT', JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);
use Cma\Services\SystemSettings;

require_once __DIR__ . '/../bootstrap.inc';
require_once __DIR__ . '/logreader_bronnen.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

// Check developer access
if (!SecurityHelper::isDeveloper()) {
    echo '<lib-message type="error">Geen toegang - alleen developers</lib-message>';
    exit;
}

// Cache directory is in site root: /site/cache/
$siteRoot = dirname(__DIR__, 2);
$cacheDir = $siteRoot . '/cache';

// All logs are consolidated under the site-root .logs/ with per-type subfolders
// (perf/, debug/, 404/, cache/, deploy/, phperrors/, access/). This is the single
// base every log path below is derived from.
$logsBase = $siteRoot . '/.logs';

// Get request parameters
$logExplicit  = isset($_GET['log']) && $_GET['log'] !== '';
$selectedLog = Request::query('log', 'perf');
$lines = min(Request::queryInt('lines') ?: 100, 500); // Hard cap at 500 lines
$filter = Request::query('filter', '');
$selectedDate = Request::query('date', date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $selectedDate)) {
    $selectedDate = date('Y-m-d'); // de datum staat in een bestandsnaam
}
$deleteAction = Request::query('action') === 'delete';
$deleteMessage = null;

// Get SQL threshold preference (-1 = off, 0 = all, 50/100/250 = filter by ms)
$sqlThreshold = (int)Cookie::get('cma_sql_threshold', '-1');

// Leegmaken: één dag (alleen bij een soort met een bestand per dag) of alle bestanden van de gekozen soort.
if ($deleteAction) {
    $deleteResult = false;
    $deleteAlles = Request::query('alles') === '1' || !cma_logreader_per_dag((string) $selectedLog);

    if ($selectedLog === 'jserrors') {
        try {
            $dataConn = \App\Library\Database::getConnection('data');
            \App\Library\Database::query("DELETE FROM tblCMAJavascriptErrors", [], $dataConn);
            $deleteResult = true;
            $deleteMessage = 'Alle JavaScript errors verwijderd';
        } catch (\Exception $e) {
            $deleteMessage = 'Kon JavaScript errors niet verwijderen: ' . $e->getMessage();
        }
    } else {
        $bestanden = cma_logreader_bestanden($selectedLog, $logsBase, (string) ini_get('error_log'), $deleteAlles ? null : $selectedDate);
        $uitkomst = cma_logreader_leegmaken($bestanden);
        $deleteResult = $bestanden !== [] && $uitkomst['mislukt'] === [];
        $deleteMessage = match (true) {
            $bestanden === [] => $deleteAlles ? 'Er zijn geen logbestanden van deze soort' : 'Er is geen logbestand van ' . $selectedDate,
            !$deleteResult => count($uitkomst['mislukt']) . ' van de ' . count($bestanden) . ' logbestanden niet leeggemaakt: ' . implode(', ', $uitkomst['mislukt']),
            !$deleteAlles => 'Log van ' . $selectedDate . ' leeggemaakt',
            count($bestanden) === 1 => 'Log leeggemaakt',
            default => 'Alle ' . count($bestanden) . ' logbestanden van deze soort leeggemaakt',
        };
    }

    // Redirect to remove action from URL (prevents re-delete on refresh)
    if ($deleteResult) {
        // Terug naar het adres waar de tool op staat (tools/logreader.php of tools.php?tool=logs)
        $terug = array_diff_key($_GET, array_flip(['action', 'alles', 'date', 'msg', 'filter']));
        $redirectUrl = strtok((string) ($_SERVER['REQUEST_URI'] ?? 'logreader.php'), '?') . '?' . http_build_query(['log' => $selectedLog] + $terug);
        header('Location: ' . $redirectUrl . '&msg=' . urlencode($deleteMessage));
        exit;
    }
}

// Check for message from redirect
$flashMessage = Request::query('msg', '');

// Get available performance log dates
$perfLogDates = [];
$perfLogDir = $logsBase . '/perf';
if (is_dir($perfLogDir)) {
    $files = glob($perfLogDir . '/perf_*.log');
    foreach ($files as $file) {
        if (preg_match('/perf_(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
            $perfLogDates[] = $matches[1];
        }
    }
    rsort($perfLogDates); // Most recent first
}

// Get available debug log dates
$debugLogDates = [];
if (is_dir($logsBase)) {
    $files = glob($logsBase . '/debug/debug_*.log');
    foreach ($files as $file) {
        if (preg_match('/debug_(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
            $debugLogDates[] = $matches[1];
        }
    }
    rsort($debugLogDates); // Most recent first
}

// Get available 404 log dates
$notFoundLogDates = [];
if (is_dir($logsBase)) {
    $files = glob($logsBase . '/404/404_*.log');
    foreach ($files as $file) {
        if (preg_match('/404_(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
            $notFoundLogDates[] = $matches[1];
        }
    }
    rsort($notFoundLogDates); // Most recent first
}

// Define available log sources
$logSources = [
    'jserrors' => [
        'name' => 'JavaScript Errors (7 dagen)',
        'path' => null,  // Database table (tblCMAJavascriptErrors), not file
        'pattern' => null,
        'hasDateSelect' => false,
        'isDatabase' => true
    ],
    'perf' => [
        'name' => 'Performance Log',
        'path' => $logsBase . '/perf/perf_' . $selectedDate . '.log',
        'pattern' => '/^{.*}$/m',
        'hasDateSelect' => true
    ],
    'debug' => [
        'name' => 'Debug Log',
        'path' => $logsBase . '/debug/debug_' . $selectedDate . '.log',
        'pattern' => null,
        'hasDateSelect' => true
    ],
    'php' => [
        'name' => 'PHP Error Log',
        'path' => ini_get('error_log'),
        'pattern' => null,
        'hasDateSelect' => false
    ],
    'cache' => [
        'name' => 'Cache Log',
        'path' => $logsBase . '/cache/cache.log',
        'pattern' => null,
        'hasDateSelect' => false
    ],
    '404' => [
        'name' => '404 Errors',
        'path' => $logsBase . '/404/404_' . $selectedDate . '.log',
        'pattern' => '/^{.*}$/m',
        'hasDateSelect' => true
    ],
    'deploy' => [
        'name' => 'Deploy Log',
        // Site-level log written by the /deploy.php webhook;
        // lives outside cma/ because deploys are a site-level concern.
        'path' => $logsBase . '/deploy/deploy.log',
        'pattern' => null,
        'hasDateSelect' => false
    ],
    'unauthorized' => [
        'name' => 'Ongeautoriseerde toegang',
        // Site-level log written by the front-end RBAC gate (config/page_roles.php +
        // enforce_page_roles()). Lives outside cma/ in the site's gitignored .logs/
        // dir. One JSON object per line (ts, file, listed, reason, role, login, ip…).
        'path' => $logsBase . '/access/unauthorized_access.log',
        'pattern' => '/^{.*}$/m',
        'hasDateSelect' => false
    ]
];

// De geplande taken van cma/cron.php (Cma\Cron\Scheduler): per taak een log per dag. Lukt het laden van de taken niet, dan ontbreken ze
// hier; het scherm Geplande taken meldt waarom.
$logDatums = ['perf' => $perfLogDates, 'debug' => $debugLogDates, '404' => $notFoundLogDates];
try {
    $cronPlanner = \Cma\Cron\Scheduler::forSite();
    foreach ($cronPlanner->tasks() as $cronKey => $cronTaak) {
        $logSources['taak_' . $cronKey] = [
            'name' => 'Taak: ' . $cronTaak->name(),
            'path' => $cronPlanner->logPath($cronKey, $selectedDate),
            'pattern' => null,
            'hasDateSelect' => true
        ];
        $logDatums['taak_' . $cronKey] = $cronPlanner->logDates($cronKey);
    }
} catch (\Throwable $e) {
    error_log('[logreader] geplande taken niet te laden: ' . $e->getMessage());
}

// Een onbekende ?log= valt terug op de standaardbron.
if (!isset($logSources[$selectedLog])) {
    $selectedLog = 'perf';
}

// De JS-fouten komen uit een tabel die migratie 9.13.0 aanmaakt; op een site die
// nog niet zo ver is bestaat hij niet.
$logTabelCheck = static function (): bool {
    try {
        $conn = \App\Library\Database::getConnection('data');
        return $conn !== null
            && \App\Library\Database::tableExistsPDO($conn, 'tblCMAJavascriptErrors');
    } catch (\Throwable $e) {
        return false;
    }
};

// Alleen tonen wat er is. Een keuze die gegarandeerd "Log bestand niet gevonden"
// oplevert leest als iets dat stuk is, terwijl er niets aan de hand is.
$beschikbareLogs = cma_logreader_beschikbare_bronnen($logSources, '', $logDatums, $logTabelCheck);

// Kwam de bezoeker binnen zonder ?log=, dan is 'perf' een default en geen keuze —
// open dan de eerste bron die er wél is in plaats van een leeg scherm.
if (!$logExplicit && !isset($beschikbareLogs[$selectedLog]) && $beschikbareLogs !== []) {
    $selectedLog = (string) array_key_first($beschikbareLogs);
}

// Een expliciet gekozen bron blijft in de lijst staan, ook als het bestand er niet
// (meer) is — anders wijst de keuzelijst iets anders aan dan wat eronder staat.
$logSources = isset($beschikbareLogs[$selectedLog])
    ? $beschikbareLogs
    : cma_logreader_beschikbare_bronnen($logSources, $selectedLog, $logDatums, $logTabelCheck);

$currentLog = $logSources[$selectedLog];
$logContent = [];
$jsErrorsData = [];
$error = null;

// Handle JavaScript errors from database (tblCMAJavascriptErrors - captured by error-handler.js)
if ($selectedLog === 'jserrors') {
    try {
        // Use 'data' connection - same as dashboard_stats.php
        $dataConn = \App\Library\Database::getConnection('data');

        // Filter to past 7 days by default
        // error_url/error_line/error_column worden wél weggeschreven (zie de
        // insert in form_api.php) maar werden hier niet opgehaald — juist de
        // plek waar de fout zit stond dus niet in het detailvenster.
        $sql = "SELECT TOP " . (int)$lines . " ID, error_message, error_stack, error_url, error_line,
                       error_column, page_url, user_agent, extra_info, datestamp
                FROM tblCMAJavascriptErrors
                WHERE datestamp >= DateAdd('d', -7, Now())
                ORDER BY datestamp DESC";
        $rs = \App\Library\Database::openRS($sql, $dataConn);
        while ($rs && !$rs->EOF) {
            // Access/ODBC hands datestamp back in the server locale (often US:
            // m/d/Y h:i:s AM/PM). Normalise to Dutch d-m-Y H:i:s; keep the raw
            // value if it doesn't parse.
            $rawDs = (string)($rs->fields['datestamp'] ?? '');
            $dsTime = $rawDs !== '' ? strtotime($rawDs) : false;
            $jsErrorsData[] = [
                'id' => $rs->fields['ID'] ?? '',
                'datestamp' => $dsTime !== false ? \App\Library\Date::displayDate($dsTime, true) : $rawDs,
                'level' => 'error',  // All entries in this table are errors
                'source' => $rs->fields['page_url'] ?? '',
                'message' => $rs->fields['error_message'] ?? '',
                'requestId' => '',  // Not stored in this table
                'user' => '',  // Not stored in this table
                'stackTrace' => $rs->fields['error_stack'] ?? '',
                'userAgent' => $rs->fields['user_agent'] ?? '',
                'file' => $rs->fields['error_url'] ?? '',
                'line' => $rs->fields['error_line'] ?? '',
                'column' => $rs->fields['error_column'] ?? '',
                'extra' => \Cma\Services\JsFoutLog::leesbareExtra((string) ($rs->fields['extra_info'] ?? '')),
            ];
            $rs->MoveNext();
        }
    } catch (\Exception $e) {
        $error = 'Kon JavaScript errors niet laden: ' . $e->getMessage();
    }
} elseif (!empty($currentLog['path']) && file_exists($currentLog['path']) && is_readable($currentLog['path'])) {
    // Read last N lines efficiently using tail-like approach
    try {
        $fileSize = filesize($currentLog['path']);
        $fileSizeMB = round($fileSize / 1024 / 1024, 1);

        // Last N lines (of the last 2 MB), newest at the end; the filter is applied over everything that was read
        $rawLines = LogreaderLaatsteRegels($currentLog['path'], $lines, (string) $filter);
        $handle = true;

        if ($handle) {
            // Process lines (filter, parse JSON, etc.)
            foreach ($rawLines as $line) {
                // Apply filter if set
                if (empty($filter) || stripos($line, $filter) !== false) {
                    // Try to parse as JSON for performance logs, 404 logs and the
                    // unauthorized-access log (all one JSON object per line).
                    if ($selectedLog === 'perf' || $selectedLog === '404' || $selectedLog === 'unauthorized') {
                        $json = json_decode($line, true);
                        if ($json) {
                            // Apply SQL threshold filter for query entries (perf log only)
                            if ($selectedLog === 'perf' && ($json['type'] ?? '') === 'query') {
                                if ($sqlThreshold === -1) {
                                    continue; // SQL logging is off
                                }
                                if ($sqlThreshold > 0 && ($json['ms'] ?? 0) < $sqlThreshold) {
                                    continue; // Below threshold
                                }
                            }
                            $logContent[] = $json;
                        }
                    } else {
                        $logContent[] = $line;
                    }
                }
            }

            // Free memory
            unset($rawLines);

            // Add file size info if large
            if ($fileSize > 10 * 1024 * 1024) {
                $error = "Logbestand is {$fileSizeMB} MB - alleen laatste 2MB wordt gelezen. Overweeg het bestand te legen.";
            }
        }

        // Reverse to show newest first
        $logContent = array_reverse($logContent);
    } catch (\Exception $e) {
        $error = 'Kon logbestand niet lezen: ' . $e->getMessage();
    }
} elseif (empty($flashMessage)) {
    // Only show error if we didn't just delete the file
    if (empty($currentLog['path'])) {
        $error = 'Log pad niet geconfigureerd';
    } elseif (isset($logDatums[$selectedLog]) || $selectedLog === 'unauthorized') {
        // Date-based logs (+ the unauthorized log, which simply may not exist until
        // the first denial): show a friendly message rather than a path error.
        $error = null; // Will show "Geen log entries gevonden" instead
    } else {
        $error = 'Log bestand niet gevonden: ' . str_replace('\\', '/', $currentLog['path']);
    }
}

// Get log settings for info panel
$sysSettings = SystemSettings::getAll();
$logSettings = [
    'perf' => [
        'label' => 'Performance logging',
        'enabled' => $sysSettings['perf_log_enabled'] ?? false,
        'path' => $logsBase . '/perf/perf_' . date('Y-m-d') . '.log',
    ],
    'cache' => [
        'label' => 'Cache logging',
        'enabled' => $sysSettings['cache_log_enabled'] ?? false,
        'path' => $logsBase . '/cache/cache.log',
    ],
    'debug' => [
        'label' => 'Debug logging',
        'enabled' => $sysSettings['debug_log_enabled'] ?? false,
        'path' => $logsBase . '/debug/debug_' . date('Y-m-d') . '.log',
    ],
    'php' => [
        'label' => 'PHP error log',
        'enabled' => true,
        'path' => ini_get('error_log'),
    ],
];
// Check if files exist
foreach ($logSettings as $key => &$setting) {
    $setting['exists'] = !empty($setting['path']) && file_exists($setting['path']);
}
unset($setting); // break the reference — otherwise a later foreach corrupts the last
                 // row (the classic PHP by-reference bug: 'php' became a copy of 'debug').

// 404: every line is sorted into a tab — a real miss, a hack attempt or an ignored
// 404 — by matching its path against the site's lists. Sorting at read time means a
// pattern added today also re-sorts what was logged before it.
$notFoundTabs = ['' => [], NotFoundLists::HACK => [], NotFoundLists::IGNORE => []];
$notFoundLijsten = [];
$notFoundBlokkades = [];
if ($selectedLog === '404') {
    $lijsten = NotFoundLists::forSite($siteRoot);
    $notFoundLijsten = $lijsten->all();
    $notFoundBlokkades = (new HackBlocker($siteRoot))->blocks();
    foreach ($logContent as $index => &$entry) {
        $entry['_lijst'] = $lijsten->classify(NotFoundLists::pathOf((string) ($entry['url'] ?? ''))) ?? '';
        $notFoundTabs[$entry['_lijst']][$index] = $entry;
    }
    unset($entry);
}
$notFoundTabIndex = ['hack' => 1, 'genegeerd' => 2, 'patronen' => 3, 'blokkades' => 4][Request::query('tab', '')] ?? 0;

// Build table data for lib-table
$tableData = [];
if ($selectedLog === 'perf' && !empty($logContent)) {
    foreach ($logContent as $entry) {
        $ms = $entry['ms'] ?? 0;
        $msFormatted = isset($entry['ms']) ? number_format($entry['ms'], 1) : '-';

        // Add color styling based on ms value
        if ($ms > 500) {
            $msFormatted = '<span class="lr-traag">' . $msFormatted . '</span>';
        } elseif ($ms > 100) {
            $msFormatted = '<span class="lr-waarschuwing">' . $msFormatted . '</span>';
        }

        $ctx = '';
        if (isset($entry['ctx']) && Arr::isArray($entry['ctx'])) {
            $ctx = '<code class="lr-klein">' . Server::htmlEncode(json_encode($entry['ctx'], JSON_UNESCAPED_UNICODE)) . '</code>';
        }

        $tableData[] = [
            'Tijd' => $selectedDate . ' ' . ($entry['ts'] ?? '-'),
            'Type' => '<code>' . Server::htmlEncode($entry['type'] ?? '-') . '</code>',
            'Naam' => Server::htmlEncode($entry['name'] ?? '-'),
            'ms' => $msFormatted,
            'Context' => $ctx
        ];
    }
}

cma_html_header('Logbestanden lezen');
echo '<body class="contentbody tools tool-logreader">';

// Toolbar with title, filters and refresh button
ToolbarHelper::start(true);
ToolbarHelper::title('Logbestanden lezen');
?>
<form method="get" class="toolbar-filters" id="logFilterForm">
    <select name="log" onchange="submitLogFilter()" class="form-control">
        <?php foreach ($logSources as $key => $source): ?>
        <option value="<?= $key ?>" <?= (string) $key === $selectedLog ? 'selected' : '' ?>><?= Server::htmlEncode($source['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php
    // Determine which date list to show based on log type
    $datesToShow = $logDatums[$selectedLog] ?? [];
    if (!empty($datesToShow)):
    ?>
    <select name="date" onchange="submitLogFilter()" class="form-control lr-w100">
        <?php foreach ($datesToShow as $logDate): ?>
        <option value="<?= $logDate ?>" <?= $selectedDate === $logDate ? 'selected' : '' ?>><?= $logDate ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <input type="hidden" name="lines" value="999999">
    <input type="text" name="filter" value="<?= Server::htmlEncode($filter) ?>" class="form-control lr-w150" placeholder="Filter...">
    <button type="button" onclick="submitLogFilter()" class="btn btn-primary btn-sm">Laden</button>
    <?php if ($selectedLog === 'perf' && $sqlThreshold > 0): ?>
    <span class="sql-threshold-indicator" title="SQL queries worden gefilterd op ≥ <?= $sqlThreshold ?>ms. Wijzig via Instellingen.">
        SQL ≥ <?= $sqlThreshold ?>ms
    </span>
    <?php endif; ?>
</form>
<script>
// Remember which log was opened last so the next /cma/tools/logreader.php
// hit (no ?log= in URL) auto-loads the same one. Storage key is namespaced
// per origin via the localStorage origin scope. Sanitised on read so a
// stale value from a removed log type can't redirect to a 404.
(function () {
    var KEY = 'cma.logreader.last';
    var current = <?= json_encode($selectedLog) ?>;
    var explicit = <?= $logExplicit ? 'true' : 'false' ?>;
    try {
        if (explicit) {
            // User landed here with ?log= in URL — remember that choice.
            localStorage.setItem(KEY, current);
        } else {
            // No ?log= → menu/direct hit. Restore the last-opened log if
            // we have one stored AND it's different from the current
            // default ('perf'), otherwise the page is already showing it.
            var last = localStorage.getItem(KEY);
            // Alleen naar een log dat er nu ook is: een onthouden keuze die
            // inmiddels verdwenen is zou je op een leeg scherm zetten.
            var beschikbaar = <?= json_encode(array_keys($logSources)) ?>;
            if (last && beschikbaar.indexOf(last) === -1) {
                localStorage.removeItem(KEY);
                last = null;
            }
            if (last && /^[a-z0-9_-]+$/i.test(last) && last !== current) {
                // Navigate on the SAME URL we were loaded from (may be
                // tools/logreader.php OR tools.php?tool=logs) — only swap ?log=.
                var url = new URL(window.location.href);
                url.searchParams.set('log', last);
                window.location.replace(url.toString());
            }
        }
    } catch (e) { /* localStorage disabled — fall back to default */ }
})();

// The delete flow redirects with ?msg=... (PRG, so a refresh doesn't re-delete). The
// server already rendered that message once; strip msg + action from the address bar
// now so it doesn't persist — switching logs won't repeat it and a refresh is clean.
(function () {
    try {
        var u = new URL(window.location.href);
        if (u.searchParams.has('msg') || u.searchParams.has('action')) {
            u.searchParams.delete('msg');
            u.searchParams.delete('action');
            u.searchParams.delete('alles');
            history.replaceState(null, '', u.toString());
        }
    } catch (e) {}
})();

function submitLogFilter() {
    var form = document.getElementById('logFilterForm');
    var fd = new FormData(form);
    try {
        var pick = fd.get('log');
        if (pick) { localStorage.setItem('cma.logreader.last', pick); }
    } catch (e) {}
    // Navigate on the SAME path we were loaded from. The tool is reachable both
    // directly (tools/logreader.php) AND via tools.php?tool=logs; a hardcoded
    // relative 'logreader.php?' breaks the latter (wrong path → ?log= dropped →
    // the localStorage restore snaps back to the last log, e.g. jserrors). Update
    // only the form-managed params, keep the rest (e.g. tool=logs) intact.
    var url = new URL(window.location.href);
    // Also drop msg/action so a delete's one-off flash never rides along to the next log.
    ['log', 'date', 'lines', 'filter', 'msg', 'action', 'alles'].forEach(function (p) { url.searchParams.delete(p); });
    new URLSearchParams(fd).forEach(function (v, k) { url.searchParams.set(k, v); });
    window.location.href = url.toString();
}
</script>
<?php
ToolbarHelper::button('javascript:location.reload()', 'lnr-sync', true, 'Vernieuwen');

// Per soort: de gekozen dag (alleen bij een soort met een bestand per dag), en altijd alles van die soort.
if (cma_logreader_per_dag((string) $selectedLog) && in_array($selectedDate, $logDatums[$selectedLog] ?? [], true)) {
    ToolbarHelper::button('javascript:logLeegmaken(false)', 'lnr-trash', true, 'Deze dag leegmaken', 'De log van ' . $selectedDate . ' leegmaken', 'logDagLeegmaken', keepText: true);
}
ToolbarHelper::button('javascript:logLeegmaken(true)', 'lnr-trash', true, 'Alles leegmaken', 'Alle logs van de soort ' . $currentLog['name'] . ' leegmaken', 'logAllesLeegmaken', keepText: true);
ToolbarHelper::button('javascript:toggleLogSettingsInfo()', 'lnr-cog', true, 'Instellingen');
ToolbarHelper::end(true);

?>
<script>
async function logLeegmaken(alles) {
    var soort = <?= json_encode($currentLog['name'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    var dag = <?= json_encode($selectedDate) ?>;
    var aantal = <?= count(cma_logreader_bestanden($selectedLog, $logsBase, (string) ini_get('error_log'))) ?>;
    var confirmed = await libConfirm(alles ? 'Alle logs van de soort ' + soort + ' leegmaken' + (aantal > 1 ? ' (' + aantal + ' bestanden)' : '') + '?' : 'De log van ' + dag + ' leegmaken?', {
        title: alles ? 'Alles leegmaken' : 'Deze dag leegmaken',
        type: 'danger',
        confirmText: 'Leegmaken',
        cancelText: 'Annuleren'
    });
    if (!confirmed) return;
    // Op het adres waar de tool op staat: tools/logreader.php of tools.php?tool=logs.
    var url = new URL(window.location.href);
    ['filter', 'msg', 'date'].forEach(function (p) { url.searchParams.delete(p); });
    url.searchParams.set('log', <?= json_encode($selectedLog) ?>);
    url.searchParams.set('action', 'delete');
    if (alles) { url.searchParams.set('alles', '1'); } else { url.searchParams.set('date', dag); }
    window.location.href = url.toString();
}

/**
 * Waarde in een detailvenster met een kopieerknop ernaast.
 *
 * Wat je uit een log meeneemt is bijna nooit de hele regel: het is één pad, één
 * foutmelding, één bestand:regel — iets om in een zoekbalk of een editor te
 * plakken. Met de hand selecteren gaat mis bij lange, afgebroken waarden, dus
 * krijgt elk veld dat je daadwerkelijk ergens anders nodig hebt zijn eigen knop.
 *
 * @param {string} waarde     wat er komt te staan
 * @param {string} [kopieer]  wat er wordt gekopieerd, als dat iets ANDERS is dan
 *                            wat er staat (het relatieve pad bij een volledige URL)
 * @param {string} [klasse]   extra klasse op de tekst, voor kleur/opmaak
 */
function logDetailWaarde(waarde, kopieer, klasse) {
    var tekst = (waarde === null || waarde === undefined || waarde === '') ? '-' : String(waarde);
    var teKopieren = (kopieer === undefined || kopieer === null || kopieer === '') ? tekst : String(kopieer);
    if (tekst === '-') {
        return '-';
    }
    return '<span class="log-detail-value">' +
        '<span class="log-detail-value__text' + (klasse ? ' ' + klasse : '') + '">' + escapeHtml(tekst) + '</span>' +
        '<button type="button" class="log-detail-copy" data-kopieer="' + escapeHtml(teKopieren) +
        '" title="Kopieer naar klembord"><span class="lnr lnr-copy"></span></button>' +
        '</span>';
}

/**
 * Het pad zonder schema en host, want dat is waarmee je verder werkt: ermee
 * zoeken in de broncode, of kijken of het bestand op de schijf staat. Wat al
 * relatief is, blijft zoals het is; wat geen leesbare URL is ook.
 */
function logDetailRelatiefPad(url) {
    if (!url) return '';
    // '//wp-login.php' (scanners) is een pad; new URL() leest het als een host.
    if (url.charAt(0) === '/') return url.replace(/[?#].*$/, '');
    try {
        return new URL(url, window.location.origin).pathname;
    } catch (e) {
        return String(url);
    }
}

// Eén luisteraar voor alle detailvensters: ze delen dezelfde knop, dus ook
// dezelfde afhandeling. De knop meldt zelf of het gelukt is — een kopieeractie
// zonder zichtbaar gevolg laat je twijfelen of je wel geklikt hebt.
document.addEventListener('click', function(e) {
    var knop = e.target.closest ? e.target.closest('.log-detail-copy') : null;
    if (!knop) return;
    e.preventDefault();
    e.stopPropagation();
    cmaCopyToClipboard(knop.dataset.kopieer).then(function() {
        knop.classList.add('is-copied');
        knop.innerHTML = '<span class="lnr lnr-checkmark-circle"></span>';
        setTimeout(function() {
            knop.classList.remove('is-copied');
            knop.innerHTML = '<span class="lnr lnr-copy"></span>';
        }, 1500);
    });
});
</script>
<?php if (!empty($flashMessage)): ?>
<lib-message class="lr-melding" type="success"><?= Server::htmlEncode($flashMessage) ?></lib-message>
<?php endif; ?>
<?php if (!empty($deleteMessage) && empty($deleteResult)): ?>
<lib-message class="lr-melding" type="warning"><?= Server::htmlEncode($deleteMessage) ?></lib-message>
<?php endif;
?>
<div id="c" class="tools">

    <?php if ($error): ?>
    <lib-message class="lr-melding-onder" type="warning">
        <?= Server::htmlEncode($error) ?>
    </lib-message>
    <?php endif; ?>

    <div class="log-settings-info" id="logSettingsInfo" hidden>
        <p class="lr-kop"><span class="cma-tool__strong">Log instellingen</span> (via Voorkeuren → Systeeminstellingen)</p>
        <lib-table><table class="listtable lr-smal">
            <thead>
                <tr>
                    <th>Log type</th>
                    <th>Status</th>
                    <th>Bestand</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($logSettings as $key => $setting): ?>
                <tr>
                    <td><?= Server::htmlEncode($setting['label']) ?></td>
                    <td><?= $setting['enabled'] ? '<span class="lr-goed">Actief</span>' : '<span class="lr-uit">Uit</span>' ?></td>
                    <td><?php if ($setting['enabled']): ?>
                        <?= $setting['exists'] ? '<span class="lr-goed">Aanwezig</span>' : '<span class="lr-waarschuwing">Niet gevonden</span>' ?>
                    <?php else: ?>
                        -
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></lib-table>
        <p class="lr-knoppen"><button type="button" class="btn btn-primary" onclick="navigateToPreferences()">Instellingen wijzigen</button></p>
    </div>
    <script>
    function toggleLogSettingsInfo() {
        var panel = document.getElementById('logSettingsInfo');
        panel.hidden = !panel.hidden;
    }
    function navigateToPreferences() {
        if (window.parent && window.parent.CMA && window.parent.CMA.loadPage) {
            window.parent.CMA.loadPage('preferences.php', 'Voorkeuren');
            return false;
        }
        // Fallback: outside the CMA shell (or shell JS failed to load).
        // The button has no href, so just navigate the iframe directly.
        var target = (window.top || window).location;
        target.href = '/cma/main.php?page=preferences.php';
        return false;
    }
    </script>

    <?php if ($selectedLog === 'jserrors'): ?>
    <?php if (!empty($jsErrorsData)): ?>
    <lib-table
        id="jsErrorsTable"
        filterable
        sortable
        resizable
        paginate="50"
        export-filename="javascript-errors"
        storage-key="logreader_jserrors"
    >
        <table class="listtable filtering" cellspacing="0" cellpadding="0">
            <thead>
                <tr class="listheader">
                    <th class="lr-w140" data-type="datetime" data-field="datestamp">Datum/tijd</th>
                    <th data-type="string" data-field="message">Foutmelding</th>
                    <th class="lr-w200" data-type="string" data-field="source">Pagina</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($jsErrorsData as $index => $row): ?>
                <tr class="jserror-row" data-index="<?= $index ?>">
                    <td class="lr-tijd" data-field="datestamp"><?= Server::htmlEncode($row['datestamp']) ?></td>
                    <td data-field="message" class="lr-bericht" title="<?= Server::htmlEncode($row['message']) ?>"><?php
                        if (!empty($row['message'])) {
                            echo Server::htmlEncode(mb_substr($row['message'], 0, 150));
                            if (mb_strlen($row['message']) > 150) echo '...';
                        } else {
                            echo '<span class="empty-value">(leeg)</span>';
                        }
                    ?></td>
                    <td class="lr-klein" data-field="source"><?= Server::htmlEncode($row['source'] ?: '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </lib-table>

    <lib-dialog id="jsErrorDetailDialog" heading="JavaScript Error Details" size="large">
        <div id="jsErrorDetailContent"></div>
        <div slot="footer">
            <button type="button" class="btn btn-cancel" onclick="this.closest('lib-dialog').close()">Sluiten</button>
            <button type="button" class="btn btn-primary" id="jsErrorKopieer"><span class="lnr lnr-copy"></span> Kopiëren</button>
        </div>
    </lib-dialog>
    <script>
    (function() {
        var jsErrorData = <?= json_encode($jsErrorsData, LOGREADER_JSON_IN_SCRIPT) ?>;
        var jsErrorTekst = '';

        document.getElementById('jsErrorKopieer').addEventListener('click', function () {
            cmaCopyToClipboard(jsErrorTekst).then(function () {
                libToast.success('Foutgegevens gekopieerd');
            }, function () {
                libToast.error('Kopiëren is niet gelukt; selecteer de tekst en kopieer hem zelf.');
            });
        });

        document.getElementById('jsErrorsTable').addEventListener('click', function(e) {
            // Ignore clicks on resize handles
            if (e.target.closest('.col-resize-handle')) return;

            var row = e.target.closest('tr.jserror-row');
            if (!row) return;

            var index = parseInt(row.dataset.index, 10);
            var entry = jsErrorData[index];
            if (!entry) return;

            // Eén knop kopieert alles (onderin): wat je met een JavaScript-fout doet, is hem in zijn geheel doorgeven of uitzoeken.
            // Daarom hier geen knop per veld; het venster en de tekst komen uit dezelfde lijst.
            var plek = entry.file ? logDetailRelatiefPad(entry.file) + (entry.line && String(entry.line) !== '0' ? ':' + entry.line : '') : '';
            var velden = [
                ['Datum/tijd', entry.datestamp, ''],
                ['Foutmelding', entry.message, 'log-detail-fout'],
                ['Pagina', entry.source, ''],
                ['Bestand', plek, 'log-detail-mono'],
                ['Stack trace', entry.stackTrace, 'trace'],
                ['Omstandigheden', entry.extra, ''],
                ['Browser', entry.userAgent, 'lr-klein']
            ].filter(function (v) { return v[1] !== null && v[1] !== undefined && v[1] !== ''; });

            var html = '<table class="log-detail-table">';
            velden.forEach(function (v) {
                html += '<tr><th>' + v[0] + '</th><td>' + (v[2] === 'trace'
                    ? '<pre class="log-detail-json log-detail-trace">' + escapeHtml(v[1]) + '</pre>'
                    : '<span class="' + v[2] + '">' + escapeHtml(v[1]) + '</span>') + '</td></tr>';
            });
            html += '</table>';
            jsErrorTekst = velden.map(function (v) {
                return v[2] === 'trace' ? v[0] + ':\n' + v[1] : v[0] + ': ' + v[1];
            }).join('\n');

            document.getElementById('jsErrorDetailContent').innerHTML = html;
            document.getElementById('jsErrorDetailDialog').open();
        });

        // escapeHtml() provided by cma-utils.js
    })();
    </script>
    <?php else: ?>
    <lib-message type="info">Geen JavaScript errors gevonden in de afgelopen 7 dagen.</lib-message>
    <?php endif; ?>

    <?php elseif ($selectedLog === 'perf' && !empty($logContent)): ?>
    <lib-table
        id="perfLogTable"
        filterable
        sortable
        resizable
        paginate="50"
        export-filename="performance-log"
        storage-key="logreader_perf"
    >
        <table class="listtable filtering" cellspacing="0" cellpadding="0">
            <thead>
                <tr class="listheader">
                    <th class="lr-w180" data-type="string" data-field="tijd">Datum/tijd</th>
                    <th class="lr-w100" data-type="string" data-field="type">Type</th>
                    <th data-type="string" data-field="naam">Naam</th>
                    <th class="lr-ms" data-type="number" data-field="ms">ms</th>
                    <th data-type="string" data-field="context" data-no-filter>Context</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tableData as $index => $row): ?>
                <tr class="log-row" data-index="<?= $index ?>">
                    <td class="lr-tijd" data-field="tijd"><?= $row['Tijd'] ?></td>
                    <td data-field="type"><?= $row['Type'] ?></td>
                    <td data-field="naam"><?= $row['Naam'] ?></td>
                    <td class="lr-rechts" data-field="ms"><?= $row['ms'] ?></td>
                    <td class="lr-context" data-field="context"><?= $row['Context'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </lib-table>
    <?php elseif ($selectedLog === '404'): ?>
    <?php
    $notFoundTabTitels = ['' => 'Gemist', NotFoundLists::HACK => 'Hackpogingen', NotFoundLists::IGNORE => 'Genegeerd'];
    $notFoundTabJson = [];
    foreach ($notFoundTabTitels as $lijst => $titel) {
        $notFoundTabJson[] = ['title' => $titel, 'count' => count($notFoundTabs[$lijst])];
    }
    $notFoundTabJson[] = ['title' => 'Patronen', 'count' => array_sum(array_map('count', $notFoundLijsten))];
    $notFoundTabJson[] = ['title' => 'Blokkades', 'count' => count($notFoundBlokkades)];
    ?>
    <cma-tabs id="notFoundTabs" remember="hash" selected="<?= $notFoundTabIndex ?>" tabs="<?= Server::htmlEncode(json_encode($notFoundTabJson, JSON_UNESCAPED_UNICODE)) ?>">
    <?php $tabNr = 0; foreach ($notFoundTabTitels as $lijst => $titel): ?>
    <div slot="tab-<?= $tabNr++ ?>" class="notfound-tab">
    <?php if (empty($notFoundTabs[$lijst])): ?>
    <lib-message type="info"><?= $lijst === '' ? 'Geen gemiste URLs op deze dag.' : 'Geen ' . Server::htmlEncode(strtolower($titel)) . ' op deze dag.' ?></lib-message>
    <?php else: ?>
    <lib-table
        class="notfound-table"
        filterable
        sortable
        resizable
        paginate="50"
        export-filename="404-<?= $lijst === '' ? 'errors' : $lijst ?>"
        storage-key="logreader_404<?= $lijst === '' ? '' : '_' . $lijst ?>"
    >
        <table class="listtable filtering" cellspacing="0" cellpadding="0">
            <thead>
                <tr class="listheader">
                    <th class="lr-w140" data-type="string" data-field="tijd">Datum/tijd</th>
                    <th class="lr-w100" data-type="string" data-field="type">Type</th>
                    <th data-type="string" data-field="url">Gevraagde URL</th>
                    <?php if ($lijst === NotFoundLists::HACK): ?>
                    <th data-type="string" data-field="ip" class="notfound-table__ip">IP</th>
                    <?php endif; ?>
                    <th class="lr-w200" data-type="string" data-field="referer">Referer</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($notFoundTabs[$lijst] as $index => $row): ?>
                <tr class="notfound-row" data-index="<?= $index ?>">
                    <td class="lr-tijd" data-field="tijd"><?= Server::htmlEncode($row['ts'] ?? '-') ?></td>
                    <td data-field="type"><?php
                        $type = $row['type'] ?? 'not_found';
                        $typeLabel = $type === 'icon_redirect' ? '<span class="lr-goed">redirect</span>' : '<span class="lr-fout">404</span>';
                        echo $typeLabel;
                    ?></td>
                    <td data-field="url" class="lr-url" title="<?= Server::htmlEncode($row['url'] ?? '') ?>"><?= Server::htmlEncode($row['url'] ?? '-') ?></td>
                    <?php if ($lijst === NotFoundLists::HACK): ?>
                    <td data-field="ip" class="notfound-table__ip"><?= Server::htmlEncode($row['ip'] ?? '-') ?></td>
                    <?php endif; ?>
                    <td data-field="referer" class="lr-referer" title="<?= Server::htmlEncode($row['referer'] ?? '') ?>"><?= Server::htmlEncode($row['referer'] ?: '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </lib-table>
    <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <div slot="tab-3" class="notfound-tab notfound-patronen">
        <p class="notfound-patronen__uitleg">Een patroon is een pad zoals <code>/wp-login.php</code>. Een <code>*</code> staat voor willekeurige tekens: <code>/wp-*</code>, <code>*.env</code>, <code>*/phpmyadmin*</code>. Hoofdletters en de querystring tellen niet mee. Wat op een lijst staat telt niet meer mee bij de gemiste URLs op het dashboard en in het dagelijkse 404-overzicht.</p>
        <form class="notfound-patronen__toevoegen" id="notFoundPatroonForm">
            <select name="lijst" class="form-control">
                <?php foreach (NotFoundLists::LABELS as $lijst => $label): ?>
                <option value="<?= $lijst ?>"><?= Server::htmlEncode($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="patroon" class="form-control notfound-patronen__invoer" placeholder="/pad of /patroon*" required>
            <button type="submit" class="btn btn-primary">Toevoegen</button>
        </form>
        <?php foreach (NotFoundLists::LABELS as $lijst => $label): ?>
        <h3 class="notfound-patronen__kop"><?= Server::htmlEncode($label) ?></h3>
        <?php if (empty($notFoundLijsten[$lijst])): ?>
        <p class="notfound-patronen__leeg">Nog geen patronen.</p>
        <?php else: ?>
        <lib-table><table class="listtable notfound-patronen__tabel">
            <thead><tr class="listheader"><th>Patroon</th><th>Toegevoegd</th><th>Door</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($notFoundLijsten[$lijst] as $patroon): ?>
                <tr>
                    <td><code><?= Server::htmlEncode($patroon['patroon']) ?></code></td>
                    <td><?= Server::htmlEncode($patroon['toegevoegd'] ?: '-') ?></td>
                    <td><?= Server::htmlEncode($patroon['door'] ?: '-') ?></td>
                    <td class="notfound-patronen__actie">
                        <button type="button" class="btn notfound-patroon-wijzig" data-lijst="<?= $lijst ?>" data-patroon="<?= Server::htmlEncode($patroon['patroon']) ?>" title="Patroon wijzigen"><span class="lnr lnr-pencil"></span></button>
                        <button type="button" class="btn notfound-patroon-verwijder" data-lijst="<?= $lijst ?>" data-patroon="<?= Server::htmlEncode($patroon['patroon']) ?>" title="Van de lijst halen"><span class="lnr lnr-trash"></span></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></lib-table>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <div slot="tab-4" class="notfound-tab notfound-patronen">
        <p class="notfound-patronen__uitleg"><?php if (Settings::get('hack_block_enabled')): ?>Een IP dat meer dan <?= (int) Settings::get('hack_block_threshold') ?> hackpogingen doet binnen <?= (int) Settings::get('hack_block_window_minutes') ?> minuten, krijgt <?= (int) Settings::get('hack_block_duration_minutes') ?> minuten lang een 403 op elke pagina. Instellen via Systeeminstellingen → Beveiliging.<?php else: ?>Blokkeren staat uit (Systeeminstellingen → Beveiliging).<?php endif; ?></p>
        <?php if (empty($notFoundBlokkades)): ?>
        <p class="notfound-patronen__leeg">Geen actieve blokkades.</p>
        <?php else: ?>
        <lib-table><table class="listtable notfound-patronen__tabel">
            <thead><tr class="listheader"><th>IP</th><th>Sinds</th><th>Tot</th><th>Pogingen</th><th>Laatste URL</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($notFoundBlokkades as $ip => $blokkade): ?>
                <tr>
                    <td><code><?= Server::htmlEncode($ip) ?></code></td>
                    <td><?= \App\Library\Date::displayDate((int) $blokkade['sinds'], true) ?></td>
                    <td><?= \App\Library\Date::displayDate((int) $blokkade['tot'], true) ?></td>
                    <td><?= (int) $blokkade['pogingen'] ?></td>
                    <td><code><?= Server::htmlEncode((string) $blokkade['laatste']) ?></code></td>
                    <td class="notfound-patronen__actie">
                        <button type="button" class="btn notfound-blokkade-opheffen" data-ip="<?= Server::htmlEncode($ip) ?>">Opheffen</button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></lib-table>
        <?php endif; ?>
    </div>
    </cma-tabs>

    <lib-dialog id="notFoundDetailDialog" heading="404 Error Details" size="large">
        <div id="notFoundDetailContent"></div>
    </lib-dialog>
    <script>
    (function() {
        var notFoundData = <?= json_encode($logContent, LOGREADER_JSON_IN_SCRIPT) ?>;
        var lijstLabels = <?= json_encode(NotFoundLists::LABELS, JSON_UNESCAPED_UNICODE) ?>;

        // Eén aanroep voor toevoegen en verwijderen; na een wijziging laadt de pagina
        // opnieuw, want elke regel van de dag kan daardoor van tabblad wisselen.
        function wijzigLijst(actie, lijst, patroon) {
            return stuur({ action: actie, lijst: lijst, patroon: patroon });
        }

        function stuur(verzoek) {
            return fetch('../api/notfound_lists.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(verzoek)
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (!data.success) throw new Error(data.error || 'Opslaan mislukt');
                cmaHerlaadMetMelding(data.melding);
            })
            .catch(function(e) {
                libAlert(e.message, { title: 'Lijst niet bijgewerkt', type: 'error' });
            });
        }

        // Voorstel = het exacte pad; de beheerder kan er een patroon van maken
        // (/wp-login.php → /wp-*) voordat het op de lijst komt.
        async function zetOpLijst(lijst, pad) {
            var patroon = await libPrompt('Pad of patroon (* = willekeurige tekens):', {
                title: lijstLabels[lijst] + ': toevoegen',
                defaultValue: pad,
                required: true,
                confirmText: 'Toevoegen'
            });
            if (patroon === null || patroon.trim() === '') return;
            wijzigLijst('add', lijst, patroon);
        }

        document.getElementById('notFoundPatroonForm').addEventListener('submit', function(e) {
            e.preventDefault();
            wijzigLijst('add', this.elements.lijst.value, this.elements.patroon.value);
        });

        document.querySelectorAll('.notfound-patroon-wijzig').forEach(function(knop) {
            knop.addEventListener('click', async function() {
                var oud = knop.dataset.patroon;
                var patroon = await libPrompt('Pad of patroon (* = willekeurige tekens):', {
                    title: lijstLabels[knop.dataset.lijst] + ': patroon wijzigen',
                    defaultValue: oud,
                    required: true,
                    confirmText: 'Wijzigen'
                });
                if (patroon === null || patroon.trim() === '' || patroon.trim() === oud) return;
                stuur({ action: 'update', lijst: knop.dataset.lijst, oud: oud, patroon: patroon });
            });
        });

        document.querySelectorAll('.notfound-patroon-verwijder').forEach(function(knop) {
            knop.addEventListener('click', async function() {
                var ok = await libConfirm('Patroon <code>' + escapeHtml(knop.dataset.patroon) + '</code> van de lijst halen?', {
                    title: lijstLabels[knop.dataset.lijst],
                    confirmText: 'Verwijderen',
                    cancelText: 'Annuleren'
                });
                if (ok) wijzigLijst('remove', knop.dataset.lijst, knop.dataset.patroon);
            });
        });

        document.querySelectorAll('.notfound-blokkade-opheffen').forEach(function(knop) {
            knop.addEventListener('click', async function() {
                var ok = await libConfirm('Blokkade van ' + knop.dataset.ip + ' opheffen?', {
                    title: 'Blokkade opheffen',
                    confirmText: 'Opheffen',
                    cancelText: 'Annuleren'
                });
                if (ok) stuur({ action: 'unblock', ip: knop.dataset.ip });
            });
        });

        document.getElementById('notFoundDetailContent').addEventListener('click', function(e) {
            var knop = e.target.closest('[data-notfound-actie]');
            if (!knop) return;
            document.getElementById('notFoundDetailDialog').close();
            if (knop.dataset.notfoundActie === 'beheer') {
                document.getElementById('notFoundTabs').selectTab(3);
            } else {
                zetOpLijst(knop.dataset.notfoundActie, knop.dataset.pad);
            }
        });

        document.getElementById('notFoundTabs').addEventListener('click', function(e) {
            // Ignore clicks on resize handles
            if (e.target.closest('.col-resize-handle')) return;

            var row = e.target.closest('tr.notfound-row');
            if (!row) return;

            var index = parseInt(row.dataset.index, 10);
            var entry = notFoundData[index];
            if (!entry) return;
            var html = '<table class="log-detail-table">';
            html += '<tr><th>Datum/tijd</th><td>' + escapeHtml(entry.ts || '-') + '</td></tr>';
            html += '<tr><th>Type</th><td>' + (entry.type === 'icon_redirect' ? '<span class="lr-goed">Redirect naar juiste locatie</span>' : '<span class="lr-fout">Niet gevonden (404)</span>') + '</td></tr>';
            // Het pad is waarmee je verder werkt: ermee zoeken in de broncode of
            // kijken of het bestand bestaat. De knop kopieert dus het pad, ook
            // als er een volledige URL staat.
            html += '<tr><th>URL</th><td>' + logDetailWaarde(entry.url, logDetailRelatiefPad(entry.url), 'log-detail-mono') + '</td></tr>';
            if (entry.redirect) {
                html += '<tr><th>Redirect naar</th><td>' + logDetailWaarde(entry.redirect, logDetailRelatiefPad(entry.redirect), 'log-detail-mono log-detail-ok') + '</td></tr>';
            }
            if (entry.referer) {
                // De verwijzende pagina kopieer je juist compleet: die plak je
                // in de adresbalk om te zien waar het misgaat.
                html += '<tr><th>Referer</th><td>' + logDetailWaarde(entry.referer) + '</td></tr>';
            }
            html += '<tr><th>Methode</th><td>' + escapeHtml(entry.method || 'GET') + '</td></tr>';
            html += '<tr><th>IP</th><td>' + logDetailWaarde(entry.ip) + '</td></tr>';
            if (entry.ua) {
                html += '<tr><th>Browser</th><td class="lr-klein">' + escapeHtml(entry.ua) + '</td></tr>';
            }
            // Alles wat de logbron verder meestuurt. Dit venster toonde een vaste lijst
            // velden, dus eigen velden van een bron stonden wel in het bestand maar nergens
            // op het scherm — en dan is de regel lezen alleen nog mogelijk op de serverschijf.
            // 'kind' (pagina of bestand) hoort daar ook bij: dat werd nergens getoond.
            var vasteVelden = { ts: 1, type: 1, url: 1, redirect: 1, referer: 1, method: 1, ip: 1, ua: 1, _lijst: 1 };
            Object.keys(entry).forEach(function(veld) {
                if (vasteVelden[veld]) return;
                var waarde = entry[veld];
                if (waarde === undefined || waarde === '') return;
                // false en null zijn hier betekenisvol ("bestond niet", "niet van toepassing"),
                // dus die worden uitgeschreven in plaats van overgeslagen.
                if (waarde === null) { waarde = 'null'; }
                else if (typeof waarde === 'object') { waarde = JSON.stringify(waarde); }
                else { waarde = String(waarde); }
                html += '<tr><th>' + escapeHtml(veld) + '</th><td class="lr-klein">' + escapeHtml(waarde) + '</td></tr>';
            });
            html += '</table>';

            // Een gemiste URL kan vanaf hier op een lijst; een die er al op staat
            // wordt beheerd op het tabblad Patronen (welk patroon raakte hem?).
            var pad = escapeHtml(logDetailRelatiefPad(entry.url));
            html += '<div class="notfound-acties">';
            if (entry._lijst) {
                html += '<span class="notfound-acties__status">Staat op de lijst ' + escapeHtml(lijstLabels[entry._lijst]) + '.</span>' +
                    '<button type="button" class="btn" data-notfound-actie="beheer">Patronen beheren</button>';
            } else {
                html += '<button type="button" class="btn btn-primary" data-notfound-actie="hack" data-pad="' + pad + '">Markeer als hackpoging</button>' +
                    '<button type="button" class="btn" data-notfound-actie="genegeerd" data-pad="' + pad + '">Negeren</button>';
            }
            html += '</div>';

            document.getElementById('notFoundDetailContent').innerHTML = html;
            document.getElementById('notFoundDetailDialog').open();
        });

        // escapeHtml() provided by cma-utils.js
    })();
    </script>
    <?php elseif ($selectedLog === 'unauthorized' && !empty($logContent)): ?>
    <lib-table
        id="unauthLogTable"
        filterable
        sortable
        resizable
        paginate="50"
        export-filename="unauthorized-access"
        storage-key="logreader_unauthorized"
    >
        <table class="listtable filtering" cellspacing="0" cellpadding="0">
            <thead>
                <tr class="listheader">
                    <th class="lr-w140" data-type="string" data-field="tijd">Datum/tijd</th>
                    <th class="lr-w130" data-type="string" data-field="reden">Reden</th>
                    <th class="lr-w90" data-type="string" data-field="inlijst">In lijst?</th>
                    <th data-type="string" data-field="bestand">Bestand</th>
                    <th class="lr-w80" data-type="string" data-field="login">Login</th>
                    <th class="lr-w90" data-type="string" data-field="rol">Rol</th>
                    <th class="lr-w120" data-type="string" data-field="ip">IP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logContent as $row): ?>
                <tr>
                    <td class="lr-tijd" data-field="tijd"><?= Server::htmlEncode($row['ts'] ?? '-') ?></td>
                    <td data-field="reden"><?php
                        $reason = (string)($row['reason'] ?? '');
                        $reasonLabels = [
                            'not_listed'    => 'niet in lijst',
                            'role_denied'   => 'rol geweigerd',
                            'not_logged_in' => 'niet ingelogd',
                        ];
                        echo '<span class="lr-fout">' . Server::htmlEncode($reasonLabels[$reason] ?? $reason) . '</span>';
                    ?></td>
                    <td data-field="inlijst"><?= !empty($row['listed'])
                        ? 'ja'
                        : '<span class="lr-waarschuwing">nee</span>' ?></td>
                    <td data-field="bestand" class="lr-bestand" title="<?= Server::htmlEncode($row['uri'] ?? '') ?>"><?= Server::htmlEncode($row['file'] ?? '-') ?></td>
                    <td data-field="login"><?= Server::htmlEncode((string)($row['login'] ?? '-')) ?></td>
                    <td data-field="rol"><?= Server::htmlEncode((string)($row['role'] ?? '-')) ?></td>
                    <td class="lr-klein" data-field="ip"><?= Server::htmlEncode($row['ip'] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </lib-table>

    <?php elseif (!empty($logContent)): ?>
    <div class="log-output"><?php
        $isPhpLog = ($selectedLog === 'php');
        if ($isPhpLog) {
            // Group the raw PHP error log into per-error entries (each starts
            // with a "[dd-Mon-yyyy hh:mm:ss ...]" timestamp) so we can classify
            // and colour each entry. Failed SQL is logged by Database::logError
            // with a leading "[SQL ERROR]" marker — those, plus PHP
            // Fatal/Parse/Uncaught errors, render as red rows.
            $entries = [];
            $current = '';
            foreach ($logContent as $line) {
                if (preg_match('/^\[\d{2}-\w{3}-\d{4}\s+\d{2}:\d{2}:\d{2}/', $line) && $current !== '') {
                    $entries[] = $current;
                    $current = '';
                }
                $current .= $line;
            }
            if ($current !== '') {
                $entries[] = $current;
            }
            foreach ($entries as $entry) {
                // Classify by the most severe keyword present.
                if (preg_match('/\[SQL ERROR\]|PHP Fatal error|PHP Parse error|Uncaught|Database Error/i', $entry)) {
                    $lvl = 'error';
                } elseif (preg_match('/\[SQL WARN\]|PHP Warning|PHP Deprecated/i', $entry)) {
                    $lvl = 'warn';
                } else {
                    $lvl = 'info';
                }
                echo '<div class="log-entry log-entry--' . $lvl . '">' . Server::htmlEncode($entry) . '</div>';
            }
        } else {
            foreach ($logContent as $line) {
                echo Server::htmlEncode($line);
            }
        }
    ?></div>
    <?php elseif (empty($error) && empty($flashMessage)): ?>
    <?php
        // Show exactly where we looked — otherwise "no entries" is indistinguishable
        // from "wrong path / file elsewhere" (e.g. after a logs-dir rename).
        $lookedIn = !empty($currentLog['isDatabase'])
            ? 'database-tabel tblCMAJavascriptErrors'
            : (!empty($currentLog['path']) ? str_replace('\\', '/', $currentLog['path']) : '(geen pad geconfigureerd)');
        $existsNote = (!empty($currentLog['path']) && !file_exists($currentLog['path'])) ? ' (bestand bestaat nog niet)' : '';
    ?>
    <lib-message type="info">Geen log entries gevonden.<br>
        <span class="lr-gezocht">Gezocht in: <code><?= Server::htmlEncode($lookedIn) ?></code><?= Server::htmlEncode($existsNote) ?></span>
    </lib-message>
    <?php endif; ?>
</div>

<?php if ($selectedLog === 'perf' && !empty($logContent)): ?>
<lib-dialog id="logDetailDialog" heading="Log details" size="large">
    <div id="logDetailContent"></div>
</lib-dialog>
<script>
(function() {
    var logData = <?= json_encode($logContent, LOGREADER_JSON_IN_SCRIPT) ?>;
    var selectedDate = <?= json_encode($selectedDate) ?>;

    document.getElementById('perfLogTable').addEventListener('click', function(e) {
        // Ignore clicks on resize handles
        if (e.target.closest('.col-resize-handle')) return;

        var row = e.target.closest('tr.log-row');
        if (!row) return;

        var index = parseInt(row.dataset.index, 10);
        var entry = logData[index];
        if (!entry) return;

        var html = '<table class="log-detail-table">';
        html += '<tr><th>Datum/tijd</th><td>' + escapeHtml(selectedDate + ' ' + (entry.ts || '-')) + '</td></tr>';
        html += '<tr><th>Type</th><td><code>' + escapeHtml(entry.type || '-') + '</code></td></tr>';
        // De naam is bij een trage query de query zelf — precies wat je in een
        // editor of query-tool plakt om hem na te lopen.
        html += '<tr><th>Naam</th><td>' + logDetailWaarde(entry.name) + '</td></tr>';
        html += '<tr><th>ms</th><td>' + (entry.ms !== undefined ? entry.ms.toFixed(1) : '-') + '</td></tr>';
        if (entry.ctx) {
            var ctxJson = JSON.stringify(entry.ctx, null, 2);
            html += '<tr><th>Context</th><td>' +
                '<div class="log-detail-value">' +
                '<pre class="log-detail-json log-detail-value__text">' + escapeHtml(ctxJson) + '</pre>' +
                '<button type="button" class="log-detail-copy" data-kopieer="' + escapeHtml(ctxJson) + '" title="Kopieer naar klembord"><span class="lnr lnr-copy"></span></button>' +
                '</div></td></tr>';
        }
        html += '</table>';

        document.getElementById('logDetailContent').innerHTML = html;
        document.getElementById('logDetailDialog').open();
    });

    // escapeHtml() provided by cma-utils.js
})();
</script>
<?php endif; ?>


</body>
</html>
