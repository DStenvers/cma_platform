<?php
/**
 * ProcessRunner - Run long-running processes from PHP
 *
 * Supports:
 * - Synchronous execution with real-time output
 * - Background execution with status polling
 * - Configurable timeouts
 * - Output to file for persistence
 */

declare(strict_types=1);

namespace Cma\Services;

class ProcessRunner
{
    private $tempDir;
    private $timeout;
    private $pollInterval;

    /**
     * @param string $tempDir Directory for output files
     * @param int|null $timeout Maximum execution time in seconds (PROCESS_TIMEOUT when omitted)
     * @param int $pollInterval Polling interval in microseconds
     */
    public function __construct($tempDir = null, $timeout = null, $pollInterval = 100000)
    {
        $this->tempDir = $tempDir ?? dirname(__DIR__, 2) . '/temp';
        $this->timeout = $timeout ?? (int) \App\Library\Settings::get('process_timeout');
        $this->pollInterval = $pollInterval;

        // Ensure temp directory exists
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0755, true);
        }
    }

    /**
     * De PHP voor de opdrachtregel (php.exe), ook onder IIS. Daar is PHP_BINARY php-cgi.exe: die leest de omgeving van het webverzoek en
     * voert het script niet uit (geen uitvoer, exitcode 0, dus "geslaagd" zonder dat er iets gebeurde). Daarom php.exe uit dezelfde map.
     */
    public static function phpCli(): string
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
        throw new \RuntimeException('De PHP voor de opdrachtregel is niet gevonden naast ' . PHP_BINARY . '.');
    }

    /**
     * Run a command synchronously with real-time output
     *
     * @param string|list<string> $command The command to run (a list runs without a shell)
     * @param callable|null $outputCallback Called with each output chunk
     * @return array ['output' => string, 'errors' => string, 'exitCode' => int, 'duration' => int]
     */
    public function runSync($command, ?callable $outputCallback = null)
    {
        // Extend PHP limits
        $previousLimit = ini_get('max_execution_time');
        set_time_limit($this->timeout + 30);
        ignore_user_abort(true);

        // Windows has no non-blocking process pipes: reading stderr would block while the child waits for a full stdout pipe (a deadlock
        // from ~64 KB of output on), and a silent child could never time out. There the output goes to temp files that are read as they grow.
        $windows = PHP_OS_FAMILY === 'Windows';
        $outFile = $errFile = '';
        if ($windows) {
            $outFile = (string) tempnam($this->tempDir, 'out');
            $errFile = (string) tempnam($this->tempDir, 'err');
            $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']];
        } else {
            $descriptors = [
                0 => ['pipe', 'r'],  // stdin
                1 => ['pipe', 'w'],  // stdout
                2 => ['pipe', 'w'],  // stderr
            ];
        }

        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            if ($windows) {
                @unlink($outFile);
                @unlink($errFile);
            }
            set_time_limit((int) $previousLimit);
            throw new \Exception('Failed to start process: ' . (is_array($command) ? implode(' ', $command) : $command));
        }

        // Close stdin
        fclose($pipes[0]);

        if (!$windows) {
            // Set streams to non-blocking
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
        }

        // What is new on a stream since the last read: a pipe chunk, or (Windows) the bytes appended to the temp file
        $filePos = [1 => 0, 2 => 0];
        $readNew = static function (int $n) use ($windows, &$pipes, &$filePos, $outFile, $errFile): string {
            if (!$windows) {
                $chunk = fread($pipes[$n], 8192);
                return $chunk === false ? '' : $chunk;
            }
            $file = $n === 1 ? $outFile : $errFile;
            clearstatcache(true, $file);
            if ((int) @filesize($file) <= $filePos[$n]) {
                return '';
            }
            $h = @fopen($file, 'rb');
            if ($h === false) {
                return '';
            }
            fseek($h, $filePos[$n]);
            $chunk = (string) fread($h, 65536);
            fclose($h);
            $filePos[$n] += strlen($chunk);
            return $chunk;
        };

        $output = '';
        $errors = '';
        $startTime = time();

        // PHP geeft de exitcode van een afgelopen proces maar één keer: bij de eerste proc_get_status() na het einde (PHP 8.1 en ouder geeft
        // proc_close() daarna -1). Die waarde bewaren we dus, en gebruiken we als proc_close() -1 geeft.
        $exitFromStatus = null;

        while (true) {
            $status = proc_get_status($process);
            if (!$status['running'] && $exitFromStatus === null && (int) ($status['exitcode'] ?? -1) !== -1) {
                $exitFromStatus = (int) $status['exitcode'];
            }

            // Read available output
            $chunk = $readNew(1);
            if ($chunk !== '') {
                $output .= $chunk;
                if ($outputCallback) {
                    $outputCallback($chunk, 'stdout');
                }
            }

            // Read available errors
            $errChunk = $readNew(2);
            if ($errChunk !== '') {
                $errors .= $errChunk;
                if ($outputCallback) {
                    $outputCallback($errChunk, 'stderr');
                }
            }

            // Check if process has finished
            if (!$status['running']) {
                // Read any remaining output
                if ($windows) {
                    while (($rest = $readNew(1)) !== '') {
                        $output .= $rest;
                    }
                    while (($rest = $readNew(2)) !== '') {
                        $errors .= $rest;
                    }
                } else {
                    $output .= stream_get_contents($pipes[1]);
                    $errors .= stream_get_contents($pipes[2]);
                }
                break;
            }

            // Check timeout
            $elapsed = time() - $startTime;
            if ($elapsed > $this->timeout) {
                // A command string runs through a shell: proc_terminate() only stops that shell, the command it launched keeps running (and
                // finishes its work), so the whole tree goes. A command list starts the program itself, without a shell; on Windows
                // proc_terminate() then stops the program, and taskkill is skipped: on some machines it hangs for half a minute or more.
                if (!is_array($command) || !$windows) {
                    self::killTree((int) $status['pid']);
                }
                proc_terminate($process, 9);
                if ($windows) {
                    @unlink($outFile);
                    @unlink($errFile);
                }
                set_time_limit((int) $previousLimit);
                throw new \Exception("Process timed out after {$this->timeout} seconds");
            }

            usleep($this->pollInterval);
        }

        if ($windows) {
            @unlink($outFile);
            @unlink($errFile);
        } else {
            fclose($pipes[1]);
            fclose($pipes[2]);
        }

        $exitCode = proc_close($process);
        if ($exitCode === -1 && $exitFromStatus !== null) {
            $exitCode = $exitFromStatus;
        }

        // Restore previous limit
        set_time_limit((int)$previousLimit);

        return [
            'output' => $output,
            'errors' => $errors,
            'exitCode' => $exitCode,
            'duration' => time() - $startTime,
            'success' => $exitCode === 0
        ];
    }

    /**
     * Run a command in the background
     *
     * @param string $command The command to run
     * @param string|null $jobId Optional job ID (auto-generated if not provided)
     * @return string The job ID for status checking
     */
    public function runAsync($command, $jobId = null)
    {
        $jobId = $jobId ?? uniqid('job_', true);
        $outputFile = $this->getOutputFile($jobId);
        $pidFile = $this->getPidFile($jobId);
        $statusFile = $this->getStatusFile($jobId);

        // Write initial status
        $this->writeStatus($jobId, [
            'status' => 'starting',
            'startTime' => date('c'),
            'command' => $command
        ]);

        // Wrap command to update status on completion
        $wrappedCommand = sprintf(
            '(%s; echo $? > %s) > %s 2>&1 & echo $!',
            $command,
            escapeshellarg($this->getExitCodeFile($jobId)),
            escapeshellarg($outputFile)
        );

        $pid = trim((string) shell_exec($wrappedCommand));

        file_put_contents($pidFile, $pid);

        $this->writeStatus($jobId, [
            'status' => 'running',
            'pid' => $pid,
            'startTime' => date('c'),
            'command' => $command
        ]);

        return $jobId;
    }

    /**
     * Check the status of a background job
     *
     * @param string $jobId The job ID from runAsync
     * @return array Status information
     */
    public function getStatus($jobId)
    {
        if (!self::validJobId($jobId)) {
            return ['status' => 'not_found', 'jobId' => (string) $jobId];
        }
        $pidFile = $this->getPidFile($jobId);
        $outputFile = $this->getOutputFile($jobId);
        $statusFile = $this->getStatusFile($jobId);
        $exitCodeFile = $this->getExitCodeFile($jobId);

        if (!file_exists($pidFile)) {
            return ['status' => 'not_found', 'jobId' => $jobId];
        }

        $pid = trim(file_get_contents($pidFile));
        $isRunning = $this->isProcessRunning($pid);
        $output = file_exists($outputFile) ? file_get_contents($outputFile) : '';
        $exitCode = file_exists($exitCodeFile) ? (int)trim(file_get_contents($exitCodeFile)) : null;

        $status = $isRunning ? 'running' : 'completed';

        return [
            'status' => $status,
            'jobId' => $jobId,
            'pid' => $pid,
            'output' => $output,
            'exitCode' => $exitCode,
            'success' => $exitCode === 0
        ];
    }

    /**
     * Wait for a background job to complete
     *
     * @param string $jobId The job ID from runAsync
     * @param callable|null $progressCallback Called periodically with status
     * @return array Final status
     */
    public function waitFor($jobId, ?callable $progressCallback = null)
    {
        $startTime = time();

        while (true) {
            $status = $this->getStatus($jobId);

            if ($progressCallback) {
                $progressCallback($status);
            }

            if ($status['status'] !== 'running') {
                return $status;
            }

            if ((time() - $startTime) > $this->timeout) {
                // Kill the process
                $pid = $status['pid'];
                if ($pid && $this->isProcessRunning($pid)) {
                    posix_kill((int)$pid, 9);
                }
                throw new \Exception("Job $jobId timed out after {$this->timeout} seconds");
            }

            usleep($this->pollInterval * 10); // Poll less frequently for async
        }
    }

    /**
     * Clean up files for a completed job
     *
     * @param string $jobId The job ID
     */
    public function cleanup($jobId)
    {
        if (!self::validJobId($jobId)) {
            return;   // nothing that could be a job of ours
        }
        $files = [
            $this->getOutputFile($jobId),
            $this->getPidFile($jobId),
            $this->getStatusFile($jobId),
            $this->getExitCodeFile($jobId)
        ];

        foreach ($files as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    /**
     * A job id becomes part of a file name, and it arrives from a URL (tools_process_test.php?job=...). Only letters, digits and . _ - are
     * allowed, and never "..": no path separators, so a file outside the temp directory can never be read or deleted through it.
     */
    private static function validJobId($jobId): bool
    {
        return is_string($jobId) && $jobId !== '' && preg_match('/^[A-Za-z0-9_.-]+$/', $jobId) === 1 && strpos($jobId, '..') === false;
    }

    private function jobFile($jobId, string $extension): string
    {
        if (!self::validJobId($jobId)) {
            throw new \InvalidArgumentException('Invalid job id');
        }
        return $this->tempDir . '/' . $jobId . '.' . $extension;
    }

    private function getOutputFile($jobId)
    {
        return $this->jobFile($jobId, 'output');
    }

    private function getPidFile($jobId)
    {
        return $this->jobFile($jobId, 'pid');
    }

    private function getStatusFile($jobId)
    {
        return $this->jobFile($jobId, 'status');
    }

    private function getExitCodeFile($jobId)
    {
        return $this->jobFile($jobId, 'exit');
    }

    /** Kill a process and everything it started (children first). */
    private static function killTree(int $pid): void
    {
        if ($pid <= 0) {
            return;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');
            return;
        }
        $children = (string) @shell_exec('pgrep -P ' . $pid . ' 2>/dev/null');
        foreach (preg_split('/\s+/', trim($children)) ?: [] as $child) {
            if ($child !== '' && ctype_digit($child)) {
                self::killTree((int) $child);
            }
        }
        if (function_exists('posix_kill')) {
            @posix_kill($pid, 9);
        } else {
            @exec('kill -9 ' . $pid . ' 2>/dev/null');
        }
    }

    private function writeStatus($jobId, array $status)
    {
        file_put_contents(
            $this->getStatusFile($jobId),
            json_encode($status, JSON_PRETTY_PRINT)
        );
    }

    private function isProcessRunning($pid)
    {
        if (empty($pid)) {
            return false;
        }

        // Check if process exists
        if (function_exists('posix_kill')) {
            return posix_kill((int)$pid, 0);
        }

        // Fallback: check /proc
        return file_exists("/proc/$pid");
    }
}
