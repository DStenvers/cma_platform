<?php
/**
 * Process Runner Test Page
 * Tests running long processes from PHP
 */
require_once dirname(__DIR__) . '/bootstrap.inc';
require_once dirname(__DIR__) . '/classes/Services/ProcessRunner.php';

use App\Library\Request;
use Cma\Services\ProcessRunner;
use Cma\ToolbarHelper;

// Check if this is an AJAX request for status
$action = Request::query('action', '');
$jobId = Request::query('job', '');

if ($action === 'status' && $jobId) {
    header('Content-Type: application/json');
    $runner = new ProcessRunner();
    echo json_encode($runner->getStatus($jobId));
    exit;
}

if ($action === 'cleanup' && $jobId) {
    header('Content-Type: application/json');
    $runner = new ProcessRunner();
    $runner->cleanup($jobId);
    echo json_encode(['success' => true]);
    exit;
}

// Handle form submission
$result = null;
$jobStarted = null;

if (Request::server('REQUEST_METHOD') === 'POST') {
    $duration = Request::postInt('duration', 10);
    $duration = max(5, min(120, $duration)); // Clamp between 5-120 seconds
    $mode = Request::post('mode', 'sync');

    $runner = new ProcessRunner(null, $duration + 30);

    // Create a test script that runs for the specified duration
    $tempDir = dirname(__DIR__) . '/temp';
    $testScript = $tempDir . '/test_' . uniqid() . '.sh';

    $scriptContent = <<<BASH
#!/bin/bash
DURATION=$duration
INTERVAL=5
for ((i=0; i<=\$duration; i+=\$INTERVAL)); do
    sleep \$INTERVAL
    echo "[\$(date '+%H:%M:%S')] Progress: \$((i+\$INTERVAL))/\$duration seconds"
done
echo ""
echo "Completed at \$(date)"
echo "STATUS: SUCCESS"
BASH;

    file_put_contents($testScript, $scriptContent);
    chmod($testScript, 0755);

    $command = "bash " . escapeshellarg($testScript);

    if ($mode === 'async') {
        // Start in background
        $jobStarted = $runner->runAsync($command);
        // Clean up script file after a delay (let it start first)
    } else {
        // Run synchronously
        $output = '';
        $result = $runner->runSync($command, function($chunk, $type) use (&$output) {
            $output .= $chunk;
        });
        $result['output'] = $output;

        // Clean up test script
        unlink($testScript);
    }
}

cma_html_header('Test van de process runner');
echo '<body class="contentbody tools tool-process-test">';
ToolbarHelper::report('Test van de process runner', false, false, false, false, 'Start een langlopend proces vanuit PHP, synchroon of op de achtergrond');
echo '<div id="c" class="tools">';
?>


<div class="test-container">
    <form method="post" id="testForm">
        <div class="form-group">
            <label for="duration">Duur (seconden):</label>
            <input type="number" id="duration" name="duration" value="10" min="5" max="120">
        </div>

        <div class="form-group">
            <label for="mode">Uitvoeringsmodus:</label>
            <select id="mode" name="mode">
                <option value="sync">Synchroon (wacht op voltooiing)</option>
                <option value="async">Asynchroon (draait op achtergrond)</option>
            </select>
        </div>

        <button type="submit" class="btn btn-primary">Test starten</button>
    </form>

    <?php if ($jobStarted): ?>
    <div id="asyncStatus" class="pt-blok">
        <h3>Achtergrondproces gestart</h3>
        <p>Job ID: <code><?= htmlspecialchars($jobStarted) ?></code></p>
        <p>Status: <span id="jobStatus" class="status-running">Wordt uitgevoerd...</span></p>
        <h4>Output:</h4>
        <div id="asyncOutput" class="output-box">Wachten op output...</div>
        <button id="cleanupBtn" class="btn" hidden>Opruimen</button>
    </div>

    <script>
    (function() {
        const jobId = <?= json_encode($jobStarted) ?>;
        const statusSpan = document.getElementById('jobStatus');
        const outputDiv = document.getElementById('asyncOutput');
        const cleanupBtn = document.getElementById('cleanupBtn');
        let pollInterval;

        function checkStatus() {
            fetch('?action=status&job=' + encodeURIComponent(jobId))
                .then(r => r.json())
                .then(data => {
                    outputDiv.textContent = data.output || 'Geen output';
                    outputDiv.scrollTop = outputDiv.scrollHeight;

                    if (data.status === 'completed') {
                        statusSpan.textContent = 'Voltooid (exit code: ' + data.exitCode + ')';
                        statusSpan.className = data.success ? 'status-completed' : 'status-error';
                        clearInterval(pollInterval);
                        cleanupBtn.hidden = false;
                    }
                });
        }

        pollInterval = setInterval(checkStatus, 1000);
        checkStatus();

        cleanupBtn.onclick = function() {
            fetch('?action=cleanup&job=' + encodeURIComponent(jobId))
                .then(() => {
                    cleanupBtn.textContent = 'Opgeruimd!';
                    cleanupBtn.disabled = true;
                });
        };
    })();
    </script>
    <?php endif; ?>

    <?php if ($result): ?>
    <div class="pt-blok">
        <h3>Resultaat</h3>
        <div class="result-info <?= $result['success'] ? 'success' : 'error' ?>">
            <span class="cma-tool__strong">Status:</span> <?= $result['success'] ? 'Geslaagd' : 'Mislukt' ?><br>
            <span class="cma-tool__strong">Exit code:</span> <?= $result['exitCode'] ?><br>
            <span class="cma-tool__strong">Duur:</span> <?= $result['duration'] ?> seconden
        </div>

        <h4>Output:</h4>
        <div class="output-box"><?= htmlspecialchars($result['output']) ?></div>

        <?php if (!empty($result['errors'])): ?>
        <h4>Fouten:</h4>
        <div class="output-box pt-fouten"><?= htmlspecialchars($result['errors']) ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

</div>
</body>
</html>
