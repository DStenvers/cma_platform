<?php
/**
 * PHP Unit Test Runner Tool
 *
 * Developer-only tool for running PHP unit tests from the CMA interface.
 * Tests are in the /tests directory and run isolated (no Cypress/browser required).
 * Uses subprocess execution to avoid function redeclaration crashes.
 */

use App\Library\Request;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';

// Developer access required
if (!SecurityHelper::isDeveloper()) {
    http_response_code(403);
    echo '<lib-message type="error">Alleen toegankelijk voor developers</lib-message>';
    exit;
}

Response::noCache();

$cmaRoot = dirname(__DIR__);
// De tests van het platformpakket zelf (in een site: vendor/stenversonline/platform/cma/tests). Daar staan src/, templates/ en de
// rest van het pakket naast cma/, waar de tests op rekenen; in de kopie cma/tests van een site ontbreken die, en faalden ruim honderd
// tests op een ontbrekend bestand. Is het pakket niet te vinden, dan de eigen map.
$pakketTests = dirname((new \ReflectionClass(\App\Library\Database::class))->getFileName(), 3) . '/cma/tests';
$testsDir = is_file($pakketTests . '/TestRunner.php') ? $pakketTests : $cmaRoot . '/tests';

// Find available test files
$testFiles = [];
if (is_dir($testsDir)) {
    foreach (glob($testsDir . '/*Test.php') as $file) {
        $name = basename($file, '.php');
        $testFiles[] = [
            'name' => $name,
            'file' => basename($file),
            'path' => $file,
            'mtime' => filemtime($file)
        ];
    }
}

/**
 * Run a single test file in a subprocess
 * Returns associative array with name, passed, failed, success, output
 */
/**
 * De PHP voor de opdrachtregel. Onder IIS is PHP_BINARY php-cgi.exe: die leest de omgeving van het webverzoek en voert het testbestand
 * niet uit (geen uitvoer, exitcode 0, dus "geslaagd" zonder dat er iets getest is). Daarom php.exe uit dezelfde map.
 */
function phpCliBinary(): string
{
    if (PHP_SAPI === 'cli') {
        return PHP_BINARY;
    }
    $map = dirname(PHP_BINARY);
    foreach ([PHP_BINARY, $map . DIRECTORY_SEPARATOR . 'php.exe', $map . DIRECTORY_SEPARATOR . 'php', PHP_BINDIR . DIRECTORY_SEPARATOR . 'php'] as $kandidaat) {
        if (is_file($kandidaat) && !preg_match('/php-cgi(\.exe)?$|php-fpm/i', basename($kandidaat))) {
            return $kandidaat;
        }
    }
    throw new \RuntimeException('De PHP voor de opdrachtregel is niet gevonden naast ' . PHP_BINARY . '; de tests kunnen niet draaien.');
}

function runTestSubprocess(string $testPath, string $testName): array
{
    $phpBinary = escapeshellarg(phpCliBinary());
    // Elke test krijgt zijn eigen tijd (anders telt de looptijd van eerdere tests mee).
    set_time_limit(120);

    // Detect if test uses TestRunner (extends TestCase) or is self-contained
    $content = file_get_contents($testPath);
    $usesTestRunner = str_contains($content, 'extends TestCase');

    if ($usesTestRunner) {
        // Run via TestRunner.php with the test name
        $testsDir = dirname($testPath);
        $runnerPath = escapeshellarg($testsDir . '/TestRunner.php');
        $testBaseName = escapeshellarg(basename($testPath, '.php'));
        $cmd = "$phpBinary $runnerPath $testBaseName 2>&1";
    } else {
        // Self-contained test - run directly
        $cmd = "$phpBinary " . escapeshellarg($testPath) . " 2>&1";
    }

    // Run in subprocess to avoid function redeclaration
    $output = '';
    $exitCode = 0;
    exec($cmd, $outputLines, $exitCode);
    $output = implode("\n", $outputLines);

    // Strip PHP startup warnings (e.g. "Module PDO_ODBC is already loaded")
    $output = preg_replace('/^(PHP )?Warning:\s+Module .* is already loaded.*\n?/m', '', $output);
    $output = preg_replace('/^X-Powered-By:.*\n?/m', '', $output);
    $output = preg_replace('/^Content-type:.*\n?/m', '', $output);
    // Strip ANSI color codes for parsing (keep original for display)
    $cleanOutput = preg_replace('/\033\[[0-9;]*m/', '', $output);
    $output = trim($output);
    $cleanOutput = trim($cleanOutput);

    // Parse results from clean output (without ANSI codes)
    $passed = 0;
    $failed = 0;
    $errors = 0;

    // TestRunner format: "Passed: X" / "Failed: X" / "Errors: X"
    if (preg_match('/Passed:\s*(\d+)/', $cleanOutput, $m)) {
        $passed = (int)$m[1];
    }
    if (preg_match('/Failed:\s*(\d+)/', $cleanOutput, $m)) {
        $failed = (int)$m[1];
    }
    if (preg_match('/Errors:\s*(\d+)/', $cleanOutput, $m)) {
        $errors = (int)$m[1];
        $failed += $errors;
    }

    // Old self-contained format: "Tests passed: X/Y" or "X tests passed, Y failed"
    if ($passed === 0 && $failed === 0) {
        if (preg_match('/(\d+)\s+tests?\s+passed/i', $cleanOutput, $m)) {
            $passed = (int)$m[1];
        }
        if (preg_match('/(\d+)\s+tests?\s+failed/i', $cleanOutput, $m)) {
            $failed = (int)$m[1];
        }
        // Format: "Tests passed: 15/15"
        if (preg_match('/passed:\s*(\d+)\s*\/\s*(\d+)/i', $cleanOutput, $m)) {
            $passed = (int)$m[1];
            $failed = (int)$m[2] - $passed;
        }
    }

    // Extract individual test method results for detail view
    $testDetails = [];
    // TestRunner format: "  ✓ testMethodName" or "  ✗ testMethodName"
    preg_match_all('/^\s*[✓✗]\s+(\S+)/m', $cleanOutput, $detailMatches, PREG_SET_ORDER);
    foreach ($detailMatches as $dm) {
        $isPass = strpos($dm[0], '✓') !== false;
        $testDetails[] = ['method' => $dm[1], 'pass' => $isPass];
    }

    // Niets geteld: dan is er ook niets aangetoond. Nooit "geslaagd" zonder één geslaagde test.
    $geenResultaat = $passed === 0 && $failed === 0;

    return [
        'name' => $testName,
        'passed' => $passed,
        'failed' => $failed,
        'success' => $failed === 0 && $exitCode === 0 && !$geenResultaat,
        'geenResultaat' => $geenResultaat,
        'output' => $cleanOutput,
        'exitCode' => $exitCode,
        'details' => $testDetails
    ];
}

// Handle AJAX run single test
if (Request::query('action', '') === 'run') {
    header('Content-Type: application/json');

    $testFile = Request::query('test', '');
    $testPath = $testsDir . '/' . basename($testFile) . '.php';

    if (!file_exists($testPath)) {
        echo json_encode(['success' => false, 'error' => 'Test bestand niet gevonden: ' . $testFile]);
        exit;
    }

    $result = runTestSubprocess($testPath, $testFile);

    echo json_encode([
        'success' => $result['success'],
        'passed' => $result['passed'],
        'failed' => $result['failed'],
        'output' => $result['output'],
        'exitCode' => $result['exitCode'],
        'geenResultaat' => $result['geenResultaat'],
        'details' => $result['details'] ?? []
    ]);
    exit;
}

// Alle tests en een selectie draaien test voor test, elk met een eigen verzoek (zie runTests() in de pagina): 300 tests in één
// verzoek liepen tegen de maximale looptijd van PHP en IIS aan.

cma_html_header('PHP Unit Tests');
echo '<BODY class="contentbody tools tool-phpunit">';

// Toolbar
$canRun = !empty($testFiles);
// Standaardtoolbar: titel en ondertitel, de acties van de pagina achter Print
ob_start();
ToolbarHelper::button('javascript:runAllTests()', 'lnr-rocket', $canRun, 'Alle tests', 'Alle tests uitvoeren', 'btnRunAll');
ToolbarHelper::button('javascript:runSelectedTests()', 'lnr-play', $canRun, 'Selectie', 'Geselecteerde tests uitvoeren', 'btnRunSelected');
$acties = ob_get_clean();
ToolbarHelper::tool('PHP Unit Tests', 'Voer de PHP-tests van het platform uit', $acties);

echo '<div id="c" class="tools">';

if (empty($testFiles)) {
    echo '<lib-message type="warning">Geen tests gevonden. Maak test bestanden aan in <code>tests/</code> met de naam <code>*Test.php</code>.</lib-message>';
}

// Results panel
echo '<div id="resultsPanel"></div>';

// Test files list
if (!empty($testFiles)):
?>
<h2><span class="lnr lnr-list"></span> Beschikbare tests <span class="cma-tool__teller">(<?= count($testFiles) ?> bestanden)</span></h2>

<?php // De standaardlijst, zonder sorteren en filteren: elke test heeft een uitvoerrij eronder, die daarbij zou loskomen ?>
<lib-table export="n">
<table class="listtable phpunit-tests">
    <thead>
        <tr>
            <th class="phpunit-kies" data-no-sort data-no-filter><input type="checkbox" id="selectAll" title="Alles selecteren"></th>
            <th class="phpunit-test" data-no-sort data-no-filter>Test</th>
            <th class="phpunit-bestand" data-no-sort data-no-filter>Bestand</th>
            <th class="phpunit-datum" data-no-sort data-no-filter>Laatst gewijzigd</th>
            <th class="phpunit-resultaat" data-no-sort data-no-filter>Resultaat</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($testFiles as $test): ?>
        <tr data-test="<?= htmlspecialchars($test['name']) ?>">
            <td><input type="checkbox" class="test-check" value="<?= htmlspecialchars($test['name']) ?>"></td>
            <td><span class="cma-tool__strong"><?= htmlspecialchars($test['name']) ?></span></td>
            <td><code><?= htmlspecialchars($test['file']) ?></code></td>
            <td><?= \App\Library\Date::displayDate($test['mtime'], true) ?></td>
            <td class="test-result"></td>
        </tr>
        <tr class="test-output-row" data-test-output="<?= htmlspecialchars($test['name']) ?>" hidden>
            <td colspan="5" class="phpunit-uitvoer"><pre class="test-output"></pre></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</lib-table>
<?php endif; ?>


<script>
(function() {
    'use strict';

    // Select all checkbox
    var selectAll = document.getElementById('selectAll');
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            var checks = document.querySelectorAll('.test-check');
            for (var i = 0; i < checks.length; i++) {
                checks[i].checked = selectAll.checked;
            }
        });
    }

    // Update select-all state when individual checkboxes change
    document.addEventListener('change', function(e) {
        if (e.target.classList.contains('test-check')) {
            var checks = document.querySelectorAll('.test-check');
            var allChecked = true;
            for (var i = 0; i < checks.length; i++) {
                if (!checks[i].checked) { allChecked = false; break; }
            }
            if (selectAll) selectAll.checked = allChecked;
        }
    });

    function getSelectedTests() {
        var checks = document.querySelectorAll('.test-check:checked');
        var tests = [];
        for (var i = 0; i < checks.length; i++) {
            tests.push(checks[i].value);
        }
        return tests;
    }

    function formatOutput(output) {
        return output
            .replace(/^(=== .* ===)$/gm, '<span class="header">$1</span>')
            .replace(/\./g, function(match, offset, str) {
                var before = str.charAt(offset - 1);
                var after = str.charAt(offset + 1);
                if (before === '.' || after === '.' || after === '\n' || after === 'F') {
                    return '<span class="pass">.</span>';
                }
                return match;
            })
            .replace(/F/g, '<span class="fail">F</span>')
            .replace(/(Passed: \d+)/g, '<span class="pass">$1</span>')
            .replace(/(Failed: \d+)/g, function(match) {
                return match.includes('0') ? '<span class="pass">' + match + '</span>' : '<span class="fail">' + match + '</span>';
            });
    }

    function setRowResult(testName, data) {
        var row = document.querySelector('tr[data-test="' + testName + '"]');
        if (!row) return;
        var cell = row.querySelector('.test-result');
        if (!cell) return;

        var html = '';
        if (data.error) {
            html = '<lib-label type="error" size="small">Fout</lib-label>';
            row.classList.add('test-failed');
            row.classList.remove('test-passed');
            data.output = data.output || data.error;
        } else if (data.geenResultaat) {
            html = '<lib-label type="error" size="small">Geen resultaat</lib-label>';
            row.classList.add('test-failed');
            row.classList.remove('test-passed');
            data.output = data.output || 'De test gaf geen uitvoer: er is niets getest.';
        } else if (data.success) {
            html = '<lib-label type="success" size="small">' + data.passed + ' geslaagd</lib-label>';
            row.classList.add('test-passed');
            row.classList.remove('test-failed');
        } else {
            html = '<lib-label type="error" size="small">' + data.failed + ' gefaald</lib-label> ';
            if (data.passed > 0) html += '<lib-label type="success" size="small">' + data.passed + ' geslaagd</lib-label>';
            row.classList.add('test-failed');
            row.classList.remove('test-passed');
        }

        // Show individual test method results if available
        if (data.details && data.details.length > 0) {
            html += '<ul class="test-detail-list">';
            data.details.forEach(function(d) {
                var icon = d.pass ? '<span class="lnr lnr-checkmark-circle phpunit-ok"></span>' : '<span class="lnr lnr-cross-circle phpunit-fout"></span>';
                html += '<li>' + icon + d.method + '</li>';
            });
            html += '</ul>';
        }

        cell.innerHTML = html;

        // Fill output row
        var outputRow = document.querySelector('tr[data-test-output="' + testName + '"]');
        if (outputRow && data.output) {
            outputRow.querySelector('.test-output').innerHTML = formatOutput(data.output);
            // Click on result row toggles output
            row.classList.add('phpunit-klikbaar');
            row.onclick = function() {
                outputRow.hidden = !outputRow.hidden;
            };
        }
    }

    function setRowLoading(testName) {
        var row = document.querySelector('tr[data-test="' + testName + '"]');
        if (!row) return;
        var cell = row.querySelector('.test-result');
        if (cell) {
            cell.innerHTML = '<lib-loader active size="small" delay="0"></lib-loader>';
        }
        // Hide output row
        var outputRow = document.querySelector('tr[data-test-output="' + testName + '"]');
        if (outputRow) outputRow.hidden = true;
    }

    function showSummary(totaal) {
        var panel = document.getElementById('resultsPanel');
        if (!panel) return;
        var mislukt = totaal.failed + totaal.zonder;
        var msgType = mislukt === 0 ? 'success' : 'error';
        var delen = [];
        if (totaal.failed) delen.push(totaal.failed + ' gefaald');
        if (totaal.zonder) delen.push(totaal.zonder + (totaal.zonder === 1 ? ' bestand' : ' bestanden') + ' zonder resultaat');
        delen.push(totaal.passed + ' geslaagd');
        var msgText = mislukt === 0 ? 'Alle tests geslaagd (' + totaal.passed + ')' : delen.join(', ');
        if (totaal.bezig) msgText = 'Bezig: ' + totaal.klaar + ' van ' + totaal.aantal + ' bestanden. ' + msgText;
        panel.innerHTML = '<lib-message type="' + (totaal.bezig ? 'info' : msgType) + '">' + msgText + '</lib-message>';
    }

    // Draait de tests test voor test, elk met een eigen verzoek (een paar tegelijk), en werkt rij en samenvatting bij zodra er een klaar is.
    var bezig = false;
    function runTests(namen) {
        if (bezig) return;
        bezig = true;
        var totaal = { passed: 0, failed: 0, zonder: 0, klaar: 0, aantal: namen.length, bezig: true };
        namen.forEach(function(name) { setRowLoading(name); });
        showSummary(totaal);
        var wachtrij = namen.slice();
        function volgende() {
            var name = wachtrij.shift();
            if (!name) return Promise.resolve();
            return fetch('?action=run&test=' + encodeURIComponent(name))
                .then(function(r) {
                    return r.text().then(function(tekst) {
                        try { return JSON.parse(tekst); } catch (e) { return { error: 'HTTP ' + r.status + ': geen leesbaar antwoord', output: tekst }; }
                    });
                })
                .catch(function(err) { return { error: err.message }; })
                .then(function(data) {
                    totaal.passed += data.passed || 0;
                    totaal.failed += data.failed || 0;
                    if (data.error || data.geenResultaat) totaal.zonder++;
                    totaal.klaar++;
                    setRowResult(name, data);
                    showSummary(totaal);
                    return volgende();
                });
        }
        var lopers = [];
        for (var i = 0; i < Math.min(3, namen.length); i++) lopers.push(volgende());
        Promise.all(lopers).then(function() {
            totaal.bezig = false;
            bezig = false;
            showSummary(totaal);
        });
    }

    window.runSelectedTests = function() {
        var selected = getSelectedTests();
        if (selected.length === 0) {
            libAlert('Selecteer eerst een of meer tests', { type: 'warning' });
            return;
        }
        runTests(selected);
    };

    window.runAllTests = function() {
        var namen = [];
        document.querySelectorAll('tr[data-test]').forEach(function(row) { namen.push(row.dataset.test); });
        runTests(namen);
    };
})();
</script>


<?php
echo '</div></BODY></HTML>';
