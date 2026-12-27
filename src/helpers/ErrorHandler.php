<?php
namespace App\Library;

class ErrorHandler
{
    /** @var array Error handler configuration */
    protected static $config = [
        'debug' => false,
        'environment' => 'production',
        'display_errors' => false,
        'log_errors' => true,
        'error_log_file' => null,
        'error_view' => null,
        'error_handling_level' => E_ALL,
        'app_name' => 'PHP Application',
        'app_url' => '',
        'exclude_paths' => ['vendor/']
    ];

    /** @var array Colors for terminal output */
    private static $colors = [
        'reset' => "\033[0m",
        'red' => "\033[31m",
        'green' => "\033[32m",
        'yellow' => "\033[33m",
        'blue' => "\033[34m",
        'magenta' => "\033[35m",
        'cyan' => "\033[36m",
        'white' => "\033[37m",
        'bold' => "\033[1m"
    ];

    /** @var array HTTP status codes */
    private static $statusCodes = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        408 => 'Request Timeout',
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout'
    ];

    /**
     * Generate HTML comment with error summary for automated testing tools
     *
     * Format: <!-- [PHP_ERROR] Type: ... | Message: ... | File: ... | Line: ... [/PHP_ERROR] -->
     *
     * @param \Throwable $exception The exception to summarize
     * @return string HTML comment containing error details
     */
    protected static function generateErrorComment(\Throwable $exception): string
    {
        $type = get_class($exception);
        $message = str_replace(['--', "\n", "\r"], ['- -', ' ', ' '], $exception->getMessage());
        $file = $exception->getFile();
        $line = $exception->getLine();

        return "<!-- [PHP_ERROR] Type: {$type} | Message: {$message} | File: {$file} | Line: {$line} [/PHP_ERROR] -->\n";
    }

    /**
     * Whether the current viewer is an admin/supervisor (or developer). They
     * get the full error detail even on production, so they can actually
     * diagnose a failure instead of seeing a generic "500".
     *
     * Defensive on purpose: SecurityHelper is a Cma\ class loaded after this
     * one and may be absent (early-boot errors, non-CMA consumers), and its own
     * DB lookup can throw while the request is already failing. Any of that is
     * treated as NOT elevated — we fail closed so details never leak.
     *
     * @return bool
     */
    protected static function viewerIsElevated(): bool
    {
        try {
            if (class_exists('\\Cma\\SecurityHelper')) {
                return \Cma\SecurityHelper::isAdmin() || \Cma\SecurityHelper::isDeveloper();
            }
        } catch (\Throwable $e) {
            // never let the elevation check itself break error handling
        }
        return false;
    }

    /**
     * Whether the current request wants a JSON error rather than an HTML page:
     * an API endpoint by URL (mirrors bootstrap.inc's $_isApiEndpoint), an
     * explicit XHR/fetch marker, an Accept: application/json, or an endpoint
     * that already declared a JSON Content-Type before it threw (the common
     * case behind a broken "Lijst laden" list fetch — form_api.php sets the
     * header up top, then a later exception would otherwise emit HTML into a
     * response the client tries to JSON.parse).
     *
     * @return bool
     */
    protected static function wantsJson(): bool
    {
        if (PHP_SAPI === 'cli') {
            return false;
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (stripos($uri, '_api.php') !== false || stripos($uri, '/api/') !== false) {
            return true;
        }
        if (strcasecmp($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '', 'XMLHttpRequest') === 0) {
            return true;
        }
        if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
            return true;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'content-type:') === 0 && stripos($header, 'application/json') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Set verbose/debug mode for error display
     *
     * @param bool $enabled True to enable verbose output, false to disable
     * @return void
     */
    public static function setVerbose(bool $enabled): void
    {
        self::$config['debug'] = $enabled;
        self::$config['display_errors'] = $enabled;
        ini_set('display_errors', $enabled ? '1' : '0');
    }

    /**
     * Days of error logs to keep when ERROR_LOG_RETENTION_DAYS is not set.
     * Older daily files are pruned on rollover.
     */
    private const ERROR_LOG_RETENTION_DAYS = 7;


    /**
     * Failures reported with report() during this request: things that were
     * caught on purpose because the operation had to go on (an audit-log
     * insert after a successful save, the mail archive), but that an admin
     * must still see. The CMA bootstrap shows them as a toast; form saves
     * return them as warnings.
     *
     * @var array<int,string>
     */
    private static array $reported = [];

    /**
     * Make a caught failure loud without ending the request: log it like an
     * uncaught one, mail it when the site asks for that, and keep the message
     * for the admin notice. Use this where the operation must continue — an
     * audit-log insert after the save itself succeeded — never as a way to
     * carry on with a broken main path; that belongs to the exception.
     */
    public static function report(\Throwable $e, string $context = ''): void
    {
        $message = ($context !== '' ? $context . ': ' : '') . $e->getMessage();
        self::$reported[] = $message;
        try {
            if (self::$config['log_errors'] ?? true) {
                self::logException($e);
            }
        } catch (\Throwable $logError) {
            error_log('[REPORTED] ' . $message);
        }
        self::mailException($e);
    }

    /**
     * Messages passed to report() in this request.
     *
     * @return array<int,string>
     */
    public static function getReported(): array
    {
        return self::$reported;
    }

    /** Retention window: ERROR_LOG_RETENTION_DAYS from .env, bounded 1..365. */
    private static function errorLogRetentionDays(): int
    {
        $days = (int) (EnvFile::value('ERROR_LOG_RETENTION_DAYS') ?? 0);
        if ($days < 1) {
            return self::ERROR_LOG_RETENTION_DAYS;
        }
        return min($days, 365);
    }

    /**
     * Turn the configured error-log path into today's file and prune old ones.
     *
     * The prune runs ONLY when today's file does not exist yet — i.e. once per
     * day, on the first request after midnight — not on every request. Scanning
     * a directory on every hit would be pure waste for a check that can only
     * change once a day.
     *
     * Retention is decided by the DATE IN THE FILENAME, not by mtime: a tool
     * that opens or copies a log would otherwise make it look fresh and keep it
     * alive forever.
     *
     * @param  string $configuredPath e.g. <root>/.logs/phperrors/php_errors.log
     * @return string                 e.g. <root>/.logs/phperrors/php_errors_2026-07-27.log
     */
    private static function prepareDailyErrorLog(string $configuredPath): string
    {
        $dir = dirname($configuredPath);
        $base = basename($configuredPath, '.log');
        $today = $dir . '/' . $base . '_' . date('Y-m-d') . '.log';

        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (is_file($today)) {
            return $today;
        }

        // First write of the day: roll over, then clean up behind us.
        if (@touch($today) === false) {
            // Can't create today's file (permissions?) — fall back to the
            // configured path rather than losing the errors entirely.
            return $configuredPath;
        }
        self::pruneErrorLogs($dir, $base);

        return $today;
    }

    /** Delete daily error logs older than the retention window. */
    private static function pruneErrorLogs(string $dir, string $base): void
    {
        $cutoff = strtotime('-' . self::errorLogRetentionDays() . ' days');
        if ($cutoff === false) {
            return;
        }
        foreach (glob($dir . '/' . $base . '_*.log') ?: [] as $file) {
            if (!preg_match('/_(\d{4}-\d{2}-\d{2})\.log$/', $file, $m)) {
                continue;
            }
            $stamp = strtotime($m[1]);
            if ($stamp !== false && $stamp < $cutoff) {
                @unlink($file);
            }
        }
    }

    /**
     * The error log this request writes to (today's file). Tools that show or
     * tail the log should ask here instead of rebuilding the path themselves.
     */
    public static function getErrorLogFile(): ?string
    {
        return self::$config['error_log_file'] ?? null;
    }

    /**
     * Register the error handler
     *
     * @param array $config Configuration options
     * @return void
     */
    public static function register(array $config = []): void
    {
        // Auto-detect environment and app name from $GLOBALS['Application'] if available
        if (isset($GLOBALS['Application'])) {
            $environment = $GLOBALS['Application']['Omgeving'] ?? $GLOBALS['Application']['omgeving'] ?? 'P';

            // Set debug mode for Local (L/O) or Test (T) environments
            $config['debug'] = $config['debug'] ?? in_array(strtoupper($environment), ['L', 'O', 'T']);
            $config['display_errors'] = $config['display_errors'] ?? in_array(strtoupper($environment), ['L', 'O', 'T']);
            $config['environment'] = strtoupper($environment);

            // Use app name from Application config
            $config['app_name'] = $config['app_name'] ?? ((string) Settings::get('app_name') ?: 'PHP Application');

            // On production, exclude E_DEPRECATED to avoid deprecated warnings breaking pages
            if (!($config['debug'] ?? false)) {
                $config['error_handling_level'] = $config['error_handling_level'] ?? (E_ALL & ~E_DEPRECATED);
            }
        }

        // Merge custom configuration with defaults
        self::$config = array_merge(self::$config, $config);

        // Start output buffering to help prevent headers being sent prematurely
        if (!self::$config['debug'] && PHP_SAPI !== 'cli' && !ob_get_level()) {
            ob_start();
        }

        // One log file per day, with retention. A single ever-growing file runs
        // into the hundreds of megabytes on a busy or misconfigured site — every
        // failing query writes a full stack trace — and then nobody opens it.
        if (self::$config['log_errors'] && self::$config['error_log_file']) {
            self::$config['error_log_file'] = self::prepareDailyErrorLog(self::$config['error_log_file']);
        }

        // Set PHP error reporting level
        error_reporting(self::$config['error_handling_level']);

        // Set PHP display_errors directive
        ini_set('display_errors', self::$config['display_errors'] ? '1' : '0');

        // Set PHP error_log directive if custom log file is specified
        if (self::$config['log_errors'] && self::$config['error_log_file']) {
            ini_set('error_log', self::$config['error_log_file']);
        }

        // Register error handler
        set_error_handler([self::class, 'handleError'], self::$config['error_handling_level']);

        // Register exception handler
        set_exception_handler([self::class, 'handleException']);

        // Register shutdown function to catch fatal errors
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    /**
     * Handle PHP errors
     *
     * @param int $level Error level
     * @param string $message Error message
     * @param string $file File where the error occurred
     * @param int $line Line number where the error occurred
     * @param array $context Error context
     * @return bool Whether the error was handled
     */
    public static function handleError(int $level, string $message, string $file, int $line, array $context = []): bool
    {
        // Check if the error should be reported based on error_reporting
        if (!(error_reporting() & $level)) {
            return false;
        }

        // @-silenced errors (error_reporting() === 0): ignore.
        if (error_reporting() === 0) {
            return true;
        }

        // On Dev/Test (O/T) — and production — a non-fatal warning/notice/
        // deprecation is LOGGED and execution CONTINUES, matching prod, instead
        // of being escalated to a 500. Only Local (L) keeps escalating.
        $nonFatal = E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING
                  | E_USER_NOTICE | E_USER_DEPRECATED;
        if (($level & $nonFatal)
                && (in_array((self::$config['environment'] ?? ''), ['O', 'T'], true)
                    || empty(self::$config['debug']))) {
            error_log(sprintf('PHP %s: %s in %s on line %d', $level, $message, $file, $line));
            return true;
        }

        throw new \ErrorException($message, 0, $level, $file, $line);

        return true;
    }

    /**
     * Handle exceptions
     *
     * @param \Throwable $exception The exception to handle
     * @return void
     */
    public static function handleException(\Throwable $exception): void
    {
        try {
            self::geenBrowsercache();

            // Basic error details for fallback
            $errorType = get_class($exception);
            $errorMessage = $exception->getMessage();
            $errorFile = $exception->getFile();
            $errorLine = $exception->getLine();
            $errorTrace = $exception->getTraceAsString();
            
            // Register a fallback error handler that will execute if something goes wrong
            // De fout die er al was toen deze afhandeling begon (bij een fatale fout aan het eind van het script, via handleShutdown,
            // is dat precies de fout die hier wordt afgehandeld). Die is dan al getoond (als JSON of als pagina): de reserve grijpt
            // alleen in bij een NIEUWE fatale fout tijdens het afhandelen. Anders kwam er na de JSON van een API nog een HTML-pagina
            // achteraan, en kon de browser het antwoord niet lezen ("Unexpected non-whitespace character after JSON").
            $errorAlBekend = error_get_last();
            register_shutdown_function(function() use ($errorType, $errorMessage, $errorFile, $errorLine, $errorTrace, $errorAlBekend) {
                $lastError = error_get_last();
                if ($lastError && $errorAlBekend && $lastError['type'] === $errorAlBekend['type'] && $lastError['message'] === $errorAlBekend['message']
                    && $lastError['file'] === $errorAlBekend['file'] && $lastError['line'] === $errorAlBekend['line']) {
                    return;
                }
                // Only show fallback if there was a fatal error after our handler started
                if ($lastError && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                    // Clear any output buffers
                    while (ob_get_level()) {
                        ob_end_clean();
                    }
                    
                    // Simple HTML output with error information
                    echo '<!DOCTYPE html>
                    <html>
                    <head>
                        <title>Critical Error</title>
                        <style>
                            body { font-family: sans-serif; padding: 0; margin: 0; background: #f8f8f8; }
                            .error-container { background: white; border: 1px solid #ddd; padding: 20px; border-radius: 5px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
                            .error-title { color: #e74c3c; font-size: 24px; margin-bottom: 15px; }
                            .error-message { margin-bottom: 20px; }
                            .error-detail { background: #f5f5f5; padding: 15px; border-left: 4px solid #e74c3c; margin-bottom: 20px; overflow-x: auto; }
                            .error-trace { font-family: monospace; white-space: pre-wrap; background: #f0f0f0; padding: 10px; font-size: 12px; overflow-x: auto; }
                            .error-meta { color: #777; font-size: 12px; margin-top: 20px; }
                            .error-meta strong { color: #555; }
                            .handler-error { background: #fff3f3; border-left: 4px solid #ff5757; margin-top: 30px; padding: 15px; }
                        </style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">

                    </head>
                    <body>' . self::maintenanceNoticeHtml() . '
                        <div class="error-container">
                            <div class="error-title">Error Handler Failure</div>
                            <p class="error-message">The error handler encountered a problem while processing the original error.</p>
                            
                            <div class="handler-error">
                                <span class="error-handler__strong">Error Handler Failed:</span> ' . htmlspecialchars($lastError['message']) . '<br>
                                <span class="error-handler__strong">In file:</span> ' . htmlspecialchars($lastError['file']) . '<br>
                                <span class="error-handler__strong">On line:</span> ' . $lastError['line'] . '
                            </div>
                            
                            <h3>Original Error:</h3>
                            <div class="error-detail">
                                <span class="error-handler__strong">' . htmlspecialchars($errorType) . ':</span> ' . htmlspecialchars($errorMessage) . '<br>
                                <span class="error-handler__strong">In file:</span> ' . htmlspecialchars($errorFile) . '<br>
                                <span class="error-handler__strong">On line:</span> ' . $errorLine . '
                            </div>
                            
                            <h3>Stack Trace:</h3>
                            <div class="error-trace">' . htmlspecialchars($errorTrace) . '</div>
                            
                            <div class="error-meta">
                                <span class="error-handler__strong">Time:</span> ' . date('Y-m-d H:i:s') . ' |
                                <span class="error-handler__strong">PHP Version:</span> ' . PHP_VERSION . ' |
                                <span class="error-handler__strong">Server:</span> ' . PHP_SAPI . '
                            </div>
                        </div>
                    </body>
                    </html>';
                    exit(1);
                }
            });
            
            // Log the exception if enabled
            if (self::$config['log_errors']) {
                self::logException($exception);
            }

            // Mail it when the site asks for that (Beheerstools → Systeeminstellingen).
            self::mailException($exception);
    
            // AJAX / fetch callers expect JSON, not an HTML error page. Emit a
            // structured JSON error so the client can parse it (and, for an
            // admin/supervisor, surface the real cause). This is what turns the
            // vague "Lijst laden: HTTP 500" on list/data endpoints into an
            // actionable message.
            if (self::wantsJson()) {
                self::renderJsonError($exception);
                return;
            }

            // If the site is in maintenance, a fatal here is most likely a side
            // effect of the mid-deploy vendor swap rather than a real application
            // bug. Surface that hint above whichever HTML error page renders below
            // (none of the HTML renderers clear the output buffer, so this survives).
            if (PHP_SAPI !== 'cli') {
                echo self::maintenanceNoticeHtml();
            }

            // Do not display errors in production with display_errors off —
            // EXCEPT for an admin/supervisor, who gets the full detailed page so
            // they can actually diagnose it.
            if (self::$config['environment'] === 'production' && !self::$config['display_errors'] && !self::viewerIsElevated()) {
                self::renderProductionError($exception);
                return;
            }

            // Otherwise, display a detailed error page
            self::renderDetailedError($exception);
            
        } catch (\Throwable $internalException) {
            // If our error handler itself throws an exception, show a simple error page
            // Clear any output buffers
            while (ob_get_level()) {
                ob_end_clean();
            }
            
            echo '<!DOCTYPE html>
            <html>
            <head>
                <title>Error Handler Failed</title>
                <style>
                    body { font-family: sans-serif; padding: 0; margin: 0; background: #f8f8f8; }
                    .error-container { background: white; border: 1px solid #ddd; padding: 20px; border-radius: 5px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
                    .error-title { color: #e74c3c; font-size: 24px; margin-bottom: 15px; }
                    .error-message { margin-bottom: 20px; }
                    .error-detail { background: #f5f5f5; padding: 15px; border-left: 4px solid #e74c3c; margin-bottom: 20px; overflow-x: auto; }
                    .error-trace { font-family: monospace; white-space: pre-wrap; background: #f0f0f0; padding: 10px; font-size: 12px; overflow-x: auto; }
                    .error-meta { color: #777; font-size: 12px; margin-top: 20px; }
                    .error-meta strong { color: #555; }
                    .handler-error { background: #fff3f3; border-left: 4px solid #ff5757; margin-top: 30px; padding: 15px; }
                </style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">

            </head>
            <body>' . self::maintenanceNoticeHtml() . '
                <div class="error-container">
                    <div class="error-title">Error Handler Failed</div>
                    <p class="error-message">The error handler encountered a problem while processing an error.</p>
                    
                    <div class="handler-error">
                        <span class="error-handler__strong">Error in Error Handler:</span> ' . htmlspecialchars($internalException->getMessage()) . '<br>
                        <span class="error-handler__strong">In file:</span> ' . htmlspecialchars($internalException->getFile()) . '<br>
                        <span class="error-handler__strong">On line:</span> ' . $internalException->getLine() . '
                    </div>
                    
                    <h3>Original Error:</h3>
                    <div class="error-detail">
                        <span class="error-handler__strong">' . htmlspecialchars(get_class($exception)) . ':</span> ' . htmlspecialchars($exception->getMessage()) . '<br>
                        <span class="error-handler__strong">In file:</span> ' . htmlspecialchars($exception->getFile()) . '<br>
                        <span class="error-handler__strong">On line:</span> ' . $exception->getLine() . '
                    </div>
                    
                    <h3>Error Handler Stack Trace:</h3>
                    <div class="error-trace">' . htmlspecialchars($internalException->getTraceAsString()) . '</div>
                    
                    <h3>Original Error Stack Trace:</h3>
                    <div class="error-trace">' . htmlspecialchars($exception->getTraceAsString()) . '</div>
                    
                    <div class="error-meta">
                        <span class="error-handler__strong">Time:</span> ' . date('Y-m-d H:i:s') . ' |
                        <span class="error-handler__strong">PHP Version:</span> ' . PHP_VERSION . ' |
                        <span class="error-handler__strong">Server:</span> ' . PHP_SAPI . '
                    </div>
                </div>
            </body>
            </html>';
            
            // Log the internal error
            error_log("Error Handler Failed: " . $internalException->getMessage() . 
                " in " . $internalException->getFile() . " on line " . $internalException->getLine() . 
                "\nOriginal error: " . $exception->getMessage());
            
            exit(1);
        }
    }

    /**
     * Handle script shutdown and catch fatal errors
     *
     * @return void
     */
    public static function handleShutdown(): void
    {
        // Get last error
        $error = error_get_last();

        // Check if a fatal error occurred
        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
            try {
                // Clear any output buffering
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
    
                // Convert to exception and handle
                $exception = new \ErrorException(
                    $error['message'],
                    0,
                    $error['type'],
                    $error['file'],
                    $error['line']
                );
    
                self::handleException($exception);
            } catch (\Throwable $internalException) {
                // If even our fallback fails, display the simplest possible error message
                echo '<!DOCTYPE html>
                <html>
                <head>
                    <title>Critical Error</title>
                    <style>
                        body { font-family: sans-serif; background: #f8f8f8; padding: 0; margin: 0; }
                        .error-box { background: white; border: 2px solid #e74c3c; padding: 20px; border-radius: 5px; max-width: 800px; margin: 0 auto; }
                        h1 { color: #e74c3c; }
                        .code { font-family: monospace; background: #f0f0f0; padding: 10px; overflow-x: auto; }
                    </style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">

                </head>
                <body>' . self::maintenanceNoticeHtml() . '
                    <div class="error-box">
                        <h1>Fatal Error</h1>
                        <p>A critical error occurred that could not be handled by the error handler:</p>
                        <div class="code">
                            <span class="error-handler__strong">' . htmlspecialchars($error['message']) . '</span><br>
                            in file: ' . htmlspecialchars($error['file']) . '<br>
                            on line: ' . $error['line'] . '
                        </div>
                        <p>The error handler itself also failed with: ' . htmlspecialchars($internalException->getMessage()) . '</p>
                        <p><small>Time: ' . date('Y-m-d H:i:s') . ' | PHP: ' . PHP_VERSION . '</small></p>
                    </div>
                </body>
                </html>';
                
                // Log the double-failure
                error_log("[CRITICAL] Both the application and error handler failed. Application Error: {$error['message']} in {$error['file']} on line {$error['line']}. Error Handler Error: {$internalException->getMessage()} in {$internalException->getFile()} on line {$internalException->getLine()}");
                
                exit(1);
            }
        }
    }

    /**
     * Mail an uncaught error to ERROR_MAIL_TO when ERROR_MAIL_ENABLED is on.
     *
     * The same error is mailed at most once an hour: a broken page that every
     * visitor hits would otherwise send one mail per request. The throttle is a
     * marker file per error signature next to the error log, so it works across
     * PHP workers without any shared state. Never throws — a mail problem must
     * not replace the error page.
     */
    protected static function mailException(\Throwable $exception): void
    {
        try {
            if (PHP_SAPI === 'cli' || !EnvFile::flag('ERROR_MAIL_ENABLED')) {
                return;
            }
            // Fouten één keer per dag mailen: dan staat de fout alleen in de foutlog, en mailt ErrorDigest 's avonds het overzicht.
            if (EnvFile::flag('ERROR_MAIL_BUNDEL')) {
                return;
            }
            $to = trim((string) EnvFile::value('ERROR_MAIL_TO'));
            if ($to === '') {
                return;
            }
            if (!self::errorMailThrottleAllows($exception)) {
                return;
            }

            $server = $_SERVER['SERVER_NAME'] ?? php_uname('n');
            $rows = [
                'Melding'     => $exception->getMessage(),
                'Type'        => get_class($exception),
                'Bestand'     => $exception->getFile() . ':' . $exception->getLine(),
                'URL'         => ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? ''),
                'Verwijzing'  => $_SERVER['HTTP_REFERER'] ?? '',
                'IP'          => $_SERVER['REMOTE_ADDR'] ?? '',
                'Browser'     => $_SERVER['HTTP_USER_AGENT'] ?? '',
                'Tijd'        => date('Y-m-d H:i:s'),
                'Omgeving'    => (string) (self::$config['environment'] ?? ''),
            ];
            $body = '<table cellpadding="4" cellspacing="0">';
            foreach ($rows as $label => $value) {
                if ($value === '') {
                    continue;
                }
                $body .= '<tr><td valign="top" style="white-space:nowrap;color:#666;">' . $label . '</td>'
                       . '<td>' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '</td></tr>';
            }
            $body .= '</table>'
                   . '<p style="color:#666;">Deze melding wordt per fout maximaal één keer per uur verstuurd. '
                   . 'De volledige log staat in het CMA onder Beheerstools → Logbestanden lezen.</p>'
                   . '<pre style="font-size:12px;white-space:pre-wrap;">'
                   . htmlspecialchars($exception->getTraceAsString(), ENT_QUOTES, 'UTF-8') . '</pre>';

            $mail = new Email();
            $mail->setSubject('Fout op ' . $server . ': ' . mb_strimwidth($exception->getMessage(), 0, 90, '…'));
            $mail->setBody($body);
            foreach (array_filter(array_map('trim', explode(',', $to))) as $recipient) {
                $mail->addRecipient($recipient);
            }
            $mail->send();
        } catch (\Throwable $mailError) {
            error_log('Error mail failed: ' . $mailError->getMessage());
        }
    }

    /**
     * Claim the throttle slot for this error. Returns false when the same
     * signature was mailed less than ERROR_MAIL_THROTTLE_SECONDS (a setting) ago. Markers
     * older than a day are removed while we are here, so the directory stays
     * as small as the number of distinct recent errors.
     */
    private static function errorMailThrottleAllows(\Throwable $exception): bool
    {
        $logFile = self::$config['error_log_file'] ?? '';
        $dir = ($logFile !== '' ? dirname($logFile) : sys_get_temp_dir()) . '/mailed';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return true; // no place to remember: mail rather than stay silent
        }
        $signature = md5(get_class($exception) . '|' . $exception->getMessage() . '|' . $exception->getFile() . '|' . $exception->getLine());
        $marker = $dir . '/' . $signature;
        $now = time();
        if (is_file($marker) && ($now - (int) @filemtime($marker)) < (int) Settings::get('error_mail_throttle_seconds')) {
            return false;
        }
        foreach (glob($dir . '/*') ?: [] as $old) {
            if ($old !== $marker && ($now - (int) @filemtime($old)) > 86400) {
                @unlink($old);
            }
        }
        @touch($marker);
        return true;
    }

    /**
     * Log an exception to the error log
     *
     * @param \Throwable $exception The exception to log
     * @return void
     */
    protected static function logException(\Throwable $exception): void
    {
        $message = self::formatExceptionForLog($exception);

        // Log to custom file if specified, otherwise use error_log()
        if (self::$config['error_log_file']) {
            $logFile = self::$config['error_log_file'];
            error_log($message . PHP_EOL, 3, $logFile);
        } else {
            error_log($message);
        }
    }

    /**
     * Format exception for logging
     *
     * @param \Throwable $exception The exception to format
     * @return string Formatted exception message
     */
    protected static function formatExceptionForLog(\Throwable $exception): string
    {
        $now = date('Y-m-d H:i:s');
        $message = "[{$now}] " . get_class($exception) . ": {$exception->getMessage()}";
        $message .= " in {$exception->getFile()}:{$exception->getLine()}";

        // Check if this is a web request or CLI
        if (PHP_SAPI !== 'cli') {
            $message .= " (URL: {$_SERVER['REQUEST_URI']}";
            if (!empty($_SERVER['HTTP_REFERER'])) {
                $message .= ", Referer: {$_SERVER['HTTP_REFERER']}";
            }
            $message .= ")";
        }

        // Add trace
        $message .= "\nStack trace:\n" . $exception->getTraceAsString();

        // Add previous exceptions if any
        $previous = $exception->getPrevious();
        if ($previous) {
            $message .= "\n\nCaused by: " . self::formatExceptionForLog($previous);
        }

        return $message;
    }

    /**
     * Locate the maintenance.flag file (raised by deploy.php around a
     * `composer update`, or by the CMA maintenance tool). Checked from a few
     * anchors because the error handler runs from vendor/ and the working
     * directory differs between the front-end and the /cma/ admin app.
     * Dependency-free (native PHP only) so it works even while the autoloader
     * and vendor/ tree are mid-swap during a deploy.
     */
    protected static function maintenanceFlagFile(): ?string
    {
        // vendor/stenversonline/platform/src/helpers/ErrorHandler.php -> app root
        $candidates = [dirname(__DIR__, 5) . '/maintenance.flag'];
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $candidates[] = rtrim($_SERVER['DOCUMENT_ROOT'], "/\\") . '/maintenance.flag';
        }
        $cwd = @getcwd();
        if (is_string($cwd) && $cwd !== '') {
            $candidates[] = $cwd . '/maintenance.flag';           // site root
            $candidates[] = dirname($cwd) . '/maintenance.flag';  // e.g. cwd == cma/
        }
        foreach ($candidates as $file) {
            if (@is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * True when the site is currently in maintenance. Mirrors the gate in
     * _bootstrap.php: a manual toggle ("manual":true) stays until an admin lifts
     * it; an unmarked deploy flag auto-expires after 20 minutes as a
     * crashed/killed-deploy safety net.
     */
    protected static function maintenanceActive(): bool
    {
        $file = self::maintenanceFlagFile();
        if ($file === null) {
            return false;
        }
        $raw  = trim((string) @file_get_contents($file));
        $data = ($raw !== '') ? json_decode($raw, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        if (empty($data['manual']) && (time() - (int) @filemtime($file)) > 1200) {
            return false; // stale deploy flag
        }
        return true;
    }

    /**
     * A self-contained maintenance banner for error pages. When the site is in
     * maintenance, a fatal is most likely a side effect of the mid-deploy swap
     * rather than a real bug — this tells the viewer so. Inline-styled and
     * position:fixed so it renders on top of any error page (even before <body>,
     * and even when stylesheets / the autoloader are unavailable during a deploy).
     * Returns '' when no maintenance is active, so callers can echo it blindly.
     */
    protected static function maintenanceNoticeHtml(): string
    {
        if (!self::maintenanceActive()) {
            return '';
        }
        return '<div role="alert" style="position:fixed;top:0;left:0;right:0;z-index:2147483647;'
            . 'box-sizing:border-box;margin:0;padding:12px 18px;background:#b8892b;color:#fff;'
            . 'font-family:system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;font-size:14px;'
            . 'line-height:1.45;text-align:center;box-shadow:0 2px 6px rgba(0,0,0,.25)">'
            . '<span style="font-weight:600">Er vindt momenteel onderhoud plaats.</span> '
            . 'Deze foutmelding is daar hoogstwaarschijnlijk het gevolg van &mdash; '
            . 'probeer het over enkele minuten opnieuw.'
            . '</div>';
    }

    /**
     * Emit a structured JSON error for AJAX/fetch callers. The shape matches
     * what the cmaApiError module in form-controller.js (handleResponse) consumes:
     *   { success:false, error, errorType, debug:{ file, line, trace, diagnostics } }
     *
     * The debug block is included for an elevated viewer (admin/supervisor/
     * developer) or in a debug environment; otherwise only a generic message is
     * returned so details never leak to ordinary users. cmaApiError shows
     * the debug block in an expandable panel when formConfig.showDetails is set
     * (also admin/developer), so the two ends agree on who sees what.
     *
     * @param \Throwable $exception The exception that was thrown
     * @return void
     */
    protected static function renderJsonError(\Throwable $exception): void
    {
        $statusCode = ($exception instanceof \HttpException) ? $exception->getStatusCode() : 500;
        self::setHttpResponseCode($statusCode);

        // Discard any partial / HTML output the failing endpoint already wrote
        // so the body is valid JSON (a list endpoint typically set its JSON
        // Content-Type up top and emitted nothing yet, but be safe).
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        // debug/display_errors are the reliable non-prod signals (they are true
        // only on L/O/T). We deliberately do NOT key off environment === 'production'
        // here: register() stores the single-letter code ('P'), not the word.
        $detailed = self::$config['debug']
            || self::$config['display_errors']
            || self::viewerIsElevated();

        $payload = [
            'success'   => false,
            'error'     => $detailed ? $exception->getMessage() : 'Er is een interne serverfout opgetreden.',
            'errorType' => $detailed ? get_class($exception) : 'ServerError',
        ];

        // Maintenance hint: a fatal during a deploy/maintenance window is most
        // likely a side effect of the mid-swap vendor tree, not a real bug.
        if (self::maintenanceActive()) {
            $payload['maintenance'] = true;
            $payload['error'] = 'Er vindt momenteel onderhoud plaats; deze fout is daar '
                . 'hoogstwaarschijnlijk het gevolg van. Probeer het over enkele minuten opnieuw.'
                . ($detailed ? ' (Oorspronkelijke fout: ' . $exception->getMessage() . ')' : '');
        }

        if ($detailed) {
            $debug = [
                'file'  => $exception->getFile(),
                'line'  => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ];
            $diagnostics = self::getDatabaseDiagnostics($exception);
            if ($diagnostics) {
                // cmaApiError (form-controller.js) reads diagnostics.likelyCauses; the PHP array
                // uses snake_case likely_causes — expose both so the client's
                // "Mogelijke oorzaak" line works without changing every reader.
                if (isset($diagnostics['likely_causes']) && !isset($diagnostics['likelyCauses'])) {
                    $diagnostics['likelyCauses'] = $diagnostics['likely_causes'];
                }
                $debug['diagnostics'] = $diagnostics;
            }
            $payload['debug'] = $debug;
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Render a production-friendly error page
     *
     * @param \Throwable $exception The exception that was thrown
     * @return void
     */
    protected static function renderProductionError(\Throwable $exception): void
    {
        $statusCode = 500;

        // Determine HTTP status code based on exception type
        if ($exception instanceof \HttpException) {
            $statusCode = $exception->getStatusCode();
        }

        // Set HTTP response code
        self::setHttpResponseCode($statusCode);

        // Check if running in CLI
        if (PHP_SAPI === 'cli') {
            echo self::$colors['red'] . "Error: " . self::$colors['reset'] .
                 $exception->getMessage() . PHP_EOL;
            exit(1);
        }

        // Check if we have a custom error view
        if (self::$config['error_view'] && file_exists(self::$config['error_view'])) {
            // Output HTML comment for automated testing tools
            echo self::generateErrorComment($exception);

            // Extract variables for the view
            $statusCode = $statusCode;
            $statusText = self::$statusCodes[$statusCode] ?? 'Server Error';
            $appName = self::$config['app_name'];

            // Include the error view
            include self::$config['error_view'];
        } else {
            // Fallback to a simple HTML error page
            $statusText = self::$statusCodes[$statusCode] ?? 'Server Error';

            // Output HTML comment for automated testing tools
            echo self::generateErrorComment($exception);

            echo '<!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>' . $statusCode . ' - ' . htmlspecialchars($statusText) . '</title>
                <style>
                    body {
                        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
                        line-height: 1.6;
                        color: #333;
                        background-color: #f5f5f5;
                        margin: 0;
                        padding: 0;
                    }
                    .container {
                        max-width: 600px;
                        margin: 100px auto;
                        padding: 30px;
                        background-color: #fff;
                        border-radius: 5px;
                        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
                        text-align: center;
                    }
                    h1 {
                        font-size: 36px;
                        margin: 0 0 20px;
                        color: #d9534f;
                    }
                    p {
                        margin: 0 0 15px;
                    }
                    .btn {
                        display: inline-block;
                        padding: 10px 20px;
                        background-color: #007bff;
                        color: #fff;
                        text-decoration: none;
                        border-radius: 3px;
                        margin-top: 20px;
                    }
                </style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">

            </head>
            <body>
                <div class="container">
                    <h1>' . $statusCode . ' - ' . htmlspecialchars($statusText) . '</h1>
                    <p>Sorry, something went wrong on our server.</p>
                    <p>Please try again later or contact the site administrator if the problem persists.</p>
                    <a href="' . htmlspecialchars(self::$config['app_url']) . '" class="btn">Go Home</a>
                </div>
            </body>
            </html>';
        }
    }

    /**
     * Get database/PDO diagnostics for common errors
     *
     * @param \Throwable $exception The exception that was thrown
     * @return array|null Diagnostic information array or null if not applicable
     */
    protected static function getDatabaseDiagnostics(\Throwable $exception): ?array
    {
        $message = $exception->getMessage();
        $diagnostics = null;

        // PDO Driver not found
        if (stripos($message, 'could not find driver') !== false) {
            // Analyze PHP environment
            $phpIniPath = php_ini_loaded_file();
            $extensionDir = ini_get('extension_dir');
            $loadedExtensions = get_loaded_extensions();
            $pdoDrivers = class_exists('PDO') ? \PDO::getAvailableDrivers() : [];

            // Detect which driver is needed. databases.json is the source of
            // truth now (conn_data global is no longer set); fall back to it.
            $neededDriver = 'unknown';
            $dsn = class_exists('\App\Library\Database')
                ? \App\Library\Database::getConfiguredDsn('data')
                : ($GLOBALS['Application']['conn_data'] ?? '');
            if (preg_match('/^(\w+):/', $dsn, $matches)) {
                $neededDriver = $matches[1];
            } elseif (isset($GLOBALS['Application']['pdo_driver'])) {
                $neededDriver = $GLOBALS['Application']['pdo_driver'];
            }

            // Build specific solution based on detected environment
            $solutions = [];
            $likelyCauses = [];

            // Check what's actually missing
            $pdoInstalled = in_array('PDO', $loadedExtensions);
            $driverInstalled = in_array('pdo_' . $neededDriver, $loadedExtensions);

            if (!$pdoInstalled) {
                $likelyCauses[] = 'PDO extension is not loaded';
                $solutions[] = [
                    'title' => 'Enable PDO Extension',
                    'steps' => [
                        "1. Edit php.ini: {$phpIniPath}",
                        '2. Find and uncomment: extension=pdo',
                        '3. Restart your web server'
                    ]
                ];
            }

            if (!$driverInstalled) {
                $likelyCauses[] = "PDO driver 'pdo_{$neededDriver}' is not loaded";

                // Check if DLL/SO file exists
                $isWindows = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
                $extFile = $isWindows ? "php_pdo_{$neededDriver}.dll" : "pdo_{$neededDriver}.so";
                $extPath = $extensionDir . DIRECTORY_SEPARATOR . $extFile;
                $fileExists = file_exists($extPath);

                if ($fileExists) {
                    $likelyCauses[] = "Extension file exists ({$extFile}) but is not enabled in php.ini";
                    $solutions[] = [
                        'title' => "✅ File Found - Just Enable It!",
                        'steps' => [
                            "1. Edit php.ini: {$phpIniPath}",
                            "2. Find and uncomment (remove ;): extension=pdo_{$neededDriver}",
                            "   OR add this line if it doesn't exist: extension=pdo_{$neededDriver}",
                            '3. Save php.ini',
                            '4. Restart your web server',
                            "5. Verify: Run 'php -m | grep pdo_{$neededDriver}'"
                        ]
                    ];
                } else {
                    $likelyCauses[] = "Extension file does NOT exist: {$extPath}";

                    // Provide specific installation instructions based on driver type
                    if ($neededDriver === 'odbc') {
                        $solutions[] = [
                            'title' => '📦 Install PDO_ODBC Extension',
                            'steps' => $isWindows ? [
                                '1. Your PHP version: ' . PHP_VERSION,
                                "2. Extension directory: {$extensionDir}",
                                '3. PDO_ODBC is usually included with PHP - check if extension_dir path is correct',
                                '4. Download PHP from windows.php.net if file is missing',
                                '5. Extract php_pdo_odbc.dll to extension directory',
                                "6. Edit php.ini ({$phpIniPath})",
                                '7. Add: extension=pdo_odbc',
                                '8. Restart web server'
                            ] : [
                                '1. Ubuntu/Debian: sudo apt-get install php-odbc php-pdo',
                                '2. CentOS/RHEL: sudo yum install php-odbc php-pdo',
                                '3. Restart web server: sudo systemctl restart apache2 (or php-fpm)',
                                "4. Verify: php -m | grep pdo_odbc"
                            ]
                        ];

                        // Add MS Access specific instructions
                        if ($isWindows && stripos($dsn, 'Access Driver') !== false) {
                            $solutions[] = [
                                'title' => '🗄️  Install Microsoft Access ODBC Driver',
                                'steps' => [
                                    '1. Download "Microsoft Access Database Engine 2016 Redistributable"',
                                    '2. URL: https://www.microsoft.com/en-us/download/details.aspx?id=54920',
                                    '3. Choose 32-bit or 64-bit to match your PHP version',
                                    '4. Run: php -i | findstr "Architecture" to check PHP bitness',
                                    '5. Install the downloaded file',
                                    '6. Restart web server after installation'
                                ]
                            ];
                        }
                    } elseif ($neededDriver === 'sqlsrv') {
                        $solutions[] = [
                            'title' => '📦 Install PDO_SQLSRV Extension (SQL Server)',
                            'steps' => $isWindows ? [
                                '1. Download Microsoft Drivers for PHP for SQL Server',
                                '2. URL: https://docs.microsoft.com/en-us/sql/connect/php/download-drivers-php-sql-server',
                                "3. Extract the .dll matching your PHP version (e.g., php_pdo_sqlsrv_" . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . "_ts.dll)",
                                "4. Copy to: {$extensionDir}",
                                "5. Edit php.ini ({$phpIniPath})",
                                '6. Add: extension=pdo_sqlsrv',
                                '7. Restart web server'
                            ] : [
                                '1. Ubuntu/Debian: sudo apt-get install php-sqlsrv php-pdo-sqlsrv',
                                '2. CentOS/RHEL: sudo yum install php-sqlsrv php-pdo-sqlsrv',
                                '3. May need Microsoft ODBC Driver: https://docs.microsoft.com/en-us/sql/connect/odbc/linux-mac/installing-the-microsoft-odbc-driver-for-sql-server',
                                '4. Restart web server'
                            ]
                        ];
                    } elseif ($neededDriver === 'mysql') {
                        $solutions[] = [
                            'title' => '📦 Install PDO_MySQL Extension',
                            'steps' => $isWindows ? [
                                "1. Extension file missing: {$extPath}",
                                '2. PDO_MySQL is usually included with PHP',
                                '3. Re-download PHP from windows.php.net',
                                '4. Extract php_pdo_mysql.dll to extension directory',
                                "5. Edit php.ini ({$phpIniPath})",
                                '6. Add: extension=pdo_mysql',
                                '7. Restart web server'
                            ] : [
                                '1. Ubuntu/Debian: sudo apt-get install php-mysql',
                                '2. CentOS/RHEL: sudo yum install php-mysqlnd',
                                '3. Restart web server',
                                "4. Verify: php -m | grep pdo_mysql"
                            ]
                        ];
                    }
                }
            }

            // Build the diagnostics array
            $diagnostics = [
                'title' => "PDO Driver '{$neededDriver}' Not Found",
                'problem' => "PHP cannot find the '{$neededDriver}' driver for PDO database connections.",
                'likely_causes' => $likelyCauses,
                'solutions' => $solutions,
                'verification' => [
                    "Run: php -m | grep pdo_{$neededDriver}",
                    'Should show: pdo_' . $neededDriver,
                    'Or visit phpinfo() and search for "PDO drivers"'
                ],
                'additional_info' => [
                    'PHP Version: ' . PHP_VERSION . ' (' . (PHP_ZTS ? 'Thread Safe' : 'Non-Thread Safe') . ')',
                    'PHP INI: ' . ($phpIniPath ?: 'Not found'),
                    'Extension Directory: ' . $extensionDir,
                    'Currently Loaded PDO Drivers: ' . (empty($pdoDrivers) ? 'None' : implode(', ', $pdoDrivers)),
                    'Operating System: ' . PHP_OS . ' (' . php_uname('r') . ')',
                    'Connection DSN: ' . $dsn
                ]
            ];
        }

        // Connection refused / Could not connect
        if (stripos($message, 'connection refused') !== false || stripos($message, 'could not connect') !== false) {
            $diagnostics = [
                'title' => 'Database Connection Refused',
                'problem' => 'Unable to establish a connection to the database server.',
                'likely_causes' => [
                    'Database server is not running',
                    'Incorrect host or port in connection string',
                    'Firewall blocking the connection',
                    'Database server not accepting remote connections'
                ],
                'solutions' => [
                    [
                        'title' => 'Verify Database Server',
                        'steps' => [
                            '1. Check if database service is running',
                            '2. Verify connection string in .env or Application config',
                            '3. Test connection with database client (SSMS, MySQL Workbench, etc.)',
                            '4. Check firewall rules allow connections on database port'
                        ]
                    ]
                ],
                'additional_info' => [
                    'Connection string location: Check .env file or $GLOBALS[\'Application\'][\'conn_data\']',
                    'Common ports: SQL Server=1433, MySQL=3306, PostgreSQL=5432'
                ]
            ];
        }

        // Access denied / Authentication failed
        if (stripos($message, 'access denied') !== false || stripos($message, 'authentication failed') !== false) {
            $diagnostics = [
                'title' => 'Database Authentication Failed',
                'problem' => 'Invalid database username or password.',
                'likely_causes' => [
                    'Incorrect username or password in connection string',
                    'User does not have permission to connect',
                    'User account is locked or expired'
                ],
                'solutions' => [
                    [
                        'title' => 'Fix Authentication',
                        'steps' => [
                            '1. Verify username and password in .env file',
                            '2. Test credentials with database management tool',
                            '3. Check user has appropriate permissions',
                            '4. Ensure user is allowed to connect from this host'
                        ]
                    ]
                ],
                'additional_info' => [
                    'Check: $GLOBALS[\'Application\'][\'conn_data\'] for connection string',
                    'Verify credentials in .env file match database users'
                ]
            ];
        }

        return $diagnostics;
    }

    /**
     * Render a detailed error page for development
     *
     * @param \Throwable $exception The exception that was thrown
     * @return void
     */
    protected static function renderDetailedError(\Throwable $exception): void
    {
        $statusCode = 500;

        // Determine HTTP status code based on exception type
        if ($exception instanceof \HttpException) {
            $statusCode = $exception->getStatusCode();
        }

        // Set HTTP response code
        self::setHttpResponseCode($statusCode);

        // Check if running in CLI
        if (PHP_SAPI === 'cli') {
            self::renderCliError($exception);
            exit(1);
        }

        // Determine if we're running locally for VS Code integration
        $isLocalEnvironment = self::isLocalEnvironment();

        // Render HTML error page
        self::renderHtmlError($exception, $isLocalEnvironment);
    }
    
    /**
     * Check if the application is running on a local environment
     * 
     * @return bool True if running locally
     */
    protected static function isLocalEnvironment(): bool
    {
        $serverName = $_SERVER['SERVER_NAME'] ?? '';
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
        
        $localHosts = [
            'localhost',
            '127.0.0.1',
            '::1'  // IPv6 localhost
        ];
        
        return in_array($serverName, $localHosts) || 
               in_array($remoteAddr, $localHosts) ||
               strpos($serverName, '.local') !== false ||
               strpos($serverName, '.test') !== false;
    }

    /**
     * Render a detailed error for CLI
     *
     * @param \Throwable $exception The exception that was thrown
     * @return void
     */
    protected static function renderCliError(\Throwable $exception): void
    {
        $c = self::$colors;
        $type = get_class($exception);

        echo "{$c['bold']}{$c['red']}Error:{$c['reset']} {$c['bold']}" .
             $exception->getMessage() . "{$c['reset']}\n\n";

        echo "{$c['bold']}Type:{$c['reset']} $type\n";
        echo "{$c['bold']}File:{$c['reset']} {$exception->getFile()}\n";
        echo "{$c['bold']}Line:{$c['reset']} {$exception->getLine()}\n\n";

        // Show database diagnostics if applicable
        $diagnostics = self::getDatabaseDiagnostics($exception);
        if ($diagnostics) {
            echo "{$c['bold']}{$c['yellow']}═══ DATABASE DIAGNOSTICS ═══{$c['reset']}\n\n";
            echo "{$c['bold']}{$c['cyan']}{$diagnostics['title']}{$c['reset']}\n";
            echo "{$diagnostics['problem']}\n\n";

            if (!empty($diagnostics['likely_causes'])) {
                echo "{$c['bold']}Likely Causes:{$c['reset']}\n";
                foreach ($diagnostics['likely_causes'] as $cause) {
                    echo "  • {$cause}\n";
                }
                echo "\n";
            }

            if (!empty($diagnostics['solutions'])) {
                echo "{$c['bold']}Solutions:{$c['reset']}\n";
                foreach ($diagnostics['solutions'] as $solution) {
                    echo "{$c['bold']}{$c['green']}{$solution['title']}:{$c['reset']}\n";
                    foreach ($solution['steps'] as $step) {
                        echo "  {$step}\n";
                    }
                    echo "\n";
                }
            }

            if (!empty($diagnostics['verification'])) {
                echo "{$c['bold']}Verification:{$c['reset']}\n";
                foreach ($diagnostics['verification'] as $verify) {
                    echo "  • {$verify}\n";
                }
                echo "\n";
            }

            if (!empty($diagnostics['additional_info'])) {
                echo "{$c['bold']}Additional Info:{$c['reset']}\n";
                foreach ($diagnostics['additional_info'] as $info) {
                    echo "  {$info}\n";
                }
                echo "\n";
            }

            echo "{$c['yellow']}═══════════════════════════════{$c['reset']}\n\n";
        }

        echo "{$c['bold']}Stack trace:{$c['reset']}\n";

        $frames = self::getTraceFrames($exception);
        foreach ($frames as $index => $frame) {
            $frameNumber = str_pad($index + 1, 2, ' ', STR_PAD_LEFT);
            $file = $frame['file'] ?? '';
            $line = $frame['line'] ?? '';
            $class = $frame['class'] ?? '';
            $function = $frame['function'] ?? '';
            $type = $frame['type'] ?? '';

            echo "{$c['magenta']}#{$frameNumber}{$c['reset']} ";

            if ($file && $line) {
                echo "{$file}:{$line}: ";
            } else {
                echo "{$c['yellow']}[internal function]:{$c['reset']} ";
            }

            if ($class) {
                echo "{$c['cyan']}{$class}{$c['reset']}";
            }

            if ($type) {
                echo "{$c['yellow']}{$type}{$c['reset']}";
            }

            if ($function) {
                echo "{$c['green']}{$function}(){$c['reset']}";
            }

            echo "\n";
        }

        // Show previous exception if any
        $previous = $exception->getPrevious();
        if ($previous) {
            echo "\n{$c['bold']}{$c['red']}Previous exception:{$c['reset']}\n\n";
            self::renderCliError($previous);
        }
    }

    /**
     * Render a detailed HTML error page
     *
     * @param \Throwable $exception The exception that was thrown
     * @param bool $isLocalEnvironment Whether the application is running locally
     * @return void
     */
    protected static function renderHtmlError(\Throwable $exception, bool $isLocalEnvironment = false): void
    {
        $frames = self::getTraceFrames($exception);
        $type = get_class($exception);
        $code = $exception->getCode();
        $message = $exception->getMessage();
        $file = $exception->getFile();
        $line = $exception->getLine();

        $fileContents = [];
        if (file_exists($file)) {
            $fileContents = self::getFileLines($file, $line, 10);
        }

        // Generate CSS class for severity
        $severityClass = 'error'; // Default
        if ($exception instanceof \ErrorException) {
            switch ($exception->getSeverity()) {
                case E_WARNING:
                case E_USER_WARNING:
                    $severityClass = 'warning';
                    break;
                case E_NOTICE:
                case E_USER_NOTICE:
                    $severityClass = 'notice';
                    break;
            }
        }

        // Output HTML comment for automated testing tools
        echo self::generateErrorComment($exception);

        // Platform version for the header. HEAVILY hardened: rendering the actual
        // error must never be blocked by a version lookup, so every step is
        // guarded and any failure falls through to 'onbekend'. Prefer the already-
        // defined constant (cheap, no I/O); only fall back to the Bootstrap reader
        // (which touches composer.json) if the constant isn't set — e.g. an error
        // so early that bootstrap.inc hadn't defined it yet.
        $platformVersion = 'onbekend';
        try {
            if (defined('CMA_APP_VERSION') && (string) CMA_APP_VERSION !== '') {
                $platformVersion = (string) CMA_APP_VERSION;
            } elseif (class_exists('\\App\\Library\\Bootstrap')
                && method_exists('\\App\\Library\\Bootstrap', 'getPlatformVersion')) {
                $v = \App\Library\Bootstrap::getPlatformVersion();
                if (is_string($v) && $v !== '') {
                    $platformVersion = $v;
                }
            }
        } catch (\Throwable $e) {
            // Swallow deliberately — showing the error matters more than its version.
        }

        self::renderErrorPageHead($type, $code, $message, $file, $line, $severityClass, $platformVersion);

        self::renderErrorDiagnostics($exception);

        self::renderErrorSourceCard($file, $line, $fileContents, $isLocalEnvironment);

        self::renderErrorDebugPanel($isLocalEnvironment, $exception);

        self::renderErrorPreviousAndFooter($exception);
    }

    /** De HTML-kop van de foutpagina: stijlen, de header met type, bestand, regel en melding, en de kopieerknop. */
    protected static function renderErrorPageHead($type, $code, $message, $file, $line, $severityClass, $platformVersion): void
    {
        // Begin output
        echo '<!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>Error: ' . htmlspecialchars($message) . '</title>
            <script src="/library/assets/js/error-handler.js"></script>
            <style>
';
        self::renderErrorPageStyles();
        echo '            </style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">

        </head>
        <body>
            <div class="container ' . $severityClass . '">
                <header class="' . $severityClass . '">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start">
                        <div>
                            <h1>' . htmlspecialchars($type) . '</h1>
                            <div class="exception-message">' . str_replace("\n", '<br>', $message) . '</div>
                            <div class="exception-type">
                                in ' . htmlspecialchars($file) . ' on line ' . $line .
                                ($code ? ' (code: ' . $code . ')' : '') . '
                            </div>
                            <div class="exception-type">CMA platform v' . htmlspecialchars($platformVersion) . '</div>
                        </div>
                        <button class="copy-button" onclick="var h=this.closest(\'header\');var t=h.querySelector(\'h1\').textContent+\' in \'+h.querySelector(\'.exception-type\').textContent.trim()+\'\\n\'+h.querySelector(\'.exception-message\').textContent;cmaCopyToClipboard(t).then(function(){this.textContent=\'Gekopieerd!\';setTimeout(function(){this.innerHTML=\'&#128203; Kopieer\'}.bind(this),2000)}.bind(this))" title="Kopieer foutmelding naar klembord">&#128203; Kopieer</button>
                    </div>
                </header>';
    }

    /** De stijlen van de foutpagina (geen variabelen: een vaste tekst). */
    protected static function renderErrorPageStyles(): void
    {
        echo '                :root {
                    --red: #d9534f;
                    --yellow: #f0ad4e;
                    --blue: #5bc0de;
                    --green: #5cb85c;
                    --gray: #f5f5f5;
                    --dark-gray: #444;
                    --border-color: #ddd;
                }

                * {
                    box-sizing: border-box;
                }

                body {
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
                    line-height: 1.6;
                    color: #333;
                    background-color: #f5f5f5;
                    margin: 0;
                    padding: 0;
                }

                .container {
                    /* Uncaught exceptions are rendered at the point of failure —
                       often nested inside a <table>/<div> of the half-built page.
                       A fixed, centered overlay (like Error::renderDialog) makes
                       the error break OUT of that layout and sit on top of the
                       viewport instead of trapped/mangled inside it. */
                    max-width: 1000px;
                    width: calc(100% - 40px);
                    position: fixed;
                    left: 50%;
                    top: 50%;
                    transform: translate(-50%, -50%);
                    max-height: 92vh;
                    overflow: auto;
                    z-index: 2147483647;
                    background: var(--gray, #f5f5f5);
                    box-shadow: 0 6px 28px rgba(0,0,0,0.35);
                    border-radius: 8px;
                    padding: 20px;
                    box-sizing: border-box;
                }

                header {
                    background-color: var(--red);
                    color: white;
                    padding: 20px;
                    margin-bottom: 20px;
                    border-radius: 4px;
                    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
                }

                header.warning {
                    background-color: var(--yellow);
                }

                header.notice {
                    background-color: var(--blue);
                }

                /* Make an uncaught error stand out: colour the whole dialog, not
                   just its header, and keep header text legible on the red. */
                .container.error {
                    background-color: var(--color-error, var(--red, #d9534f));
                }

                /* Let the header blend into the red container — no raised card. */
                .container.error header {
                    box-shadow: none;
                    background-color: var(--color-error, var(--red, #d9534f));
                    padding-left: 8px;
                }

                .exception-message,
                .exception-type {
                    color: #ffffff;
                }

                header.error h1 {
                    color: #ffffff;
                    font-size: 18px;
                    padding-top: 0;
                    padding-left: 0;
                    border: 0;
                }

                header.error h1::before {
                    display: none;
                }

                h1, h2, h3 {
                    margin-top: 0;
                }

                .exception-message {
                    font-size: 18px;
                    font-weight: normal;
                    margin-bottom: 0;
                }

                .exception-type {
                    font-size: 14px;
                    opacity: 0.8;
                }

                .card {
                    background-color: white;
                    border-radius: 4px;
                    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
                    margin-bottom: 20px;
                    overflow: hidden;
                }

                .card-header {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    background-color: var(--gray);
                    padding: 15px 20px;
                    border-bottom: 1px solid var(--border-color);
                    font-weight: bold;
                }

                .card-body {
                    padding: 20px;
                }

                .error-details {
                    background-color: var(--dark-gray);
                    color: white;
                    padding: 15px 20px;
                    border-radius: 4px;
                    margin-bottom: 20px;
                    font-family: Monaco, Consolas, "Courier New", monospace;
                    overflow-x: auto;
                }

                .error-details .file-path {
                    opacity: 0.8;
                    font-size: 14px;
                }

                pre {
                    background-color: var(--gray);
                    padding: 15px;
                    border-radius: 4px;
                    overflow-x: auto;
                    margin: 0;
                    font-family: Monaco, Consolas, "Courier New", monospace;
                }

                code {
                    font-family: Monaco, Consolas, "Courier New", monospace;
                }

                .line-numbers {
                    float: left;
                    text-align: right;
                    padding-right: 20px;
                    width: 50px;
                    color: #999;
                    -webkit-user-select: none;
                    -moz-user-select: none;
                    -ms-user-select: none;
                    user-select: none;
                }

                .error-line {
                    background-color: rgba(255, 0, 0, 0.1);
                    width: 100%;
                    display: inline-block;
                }

                .code-context {
                    display: flex;
                }

                .stack-trace {
                    list-style-type: none;
                    padding: 0;
                    margin: 0;
                }

                .stack-frame {
                    padding: 10px 15px;
                    border-bottom: 1px solid var(--border-color);
                }

                .stack-frame:last-child {
                    border-bottom: none;
                }

                .stack-frame.vendor {
                    opacity: 0.7;
                }

                .stack-frame-number {
                    background-color: var(--gray);
                    color: var(--dark-gray);
                    border-radius: 4px;
                    padding: 2px 6px;
                    margin-right: 10px;
                    font-size: 12px;
                }

                .stack-frame-file {
                    font-family: Monaco, Consolas, "Courier New", monospace;
                    font-size: 14px;
                    color: var(--dark-gray);
                }

                .stack-frame-line {
                    background-color: var(--red);
                    color: white;
                    border-radius: 4px;
                    padding: 2px 6px;
                    font-size: 12px;
                    margin-left: 10px;
                }

                .stack-frame-function {
                    font-family: Monaco, Consolas, "Courier New", monospace;
                    font-size: 14px;
                    margin-top: 5px;
                    color: var(--dark-gray);
                }

                .stack-frame-class {
                    color: var(--blue);
                }

                .stack-frame-separator {
                    color: #999;
                }

                .stack-frame-function-name {
                    color: var(--green);
                }

                .tab-buttons {
                    display: flex;
                    border-bottom: 1px solid var(--border-color);
                    background-color: var(--gray);
                }

                .tab-button {
                    padding: 10px 20px;
                    background-color: transparent;
                    border: none;
                    border-bottom: 2px solid transparent;
                    cursor: pointer;
                    font-size: 14px;
                    outline: none;
                    color: #555 !important;
                }

                .tab-button:hover {
                    color: #333 !important;
                    background-color: rgba(0, 0, 0, 0.05);
                }

                .tab-button.active {
                    border-bottom-color: var(--blue);
                    font-weight: bold;
                    color: #333 !important;
                }

                .tab-content {
                    display: none;
                    padding: 20px;
                }

                .tab-content.active {
                    display: block;
                }

                .request-data {
                    width: 100%;
                    border-collapse: collapse;
                }

                .request-data th, .request-data td {
                    text-align: left;
                    padding: 8px;
                    border-bottom: 1px solid var(--border-color);
                }

                .request-data th {
                    background-color: var(--gray);
                }

                @media (max-width: 768px) {
                    body {
                        padding: 0;
                    }

                    .card-header, .card-body {
                        padding: 10px;
                    }

                    .error-details {
                        padding: 10px;
                    }

                    pre {
                        padding: 10px;
                    }

                    .stack-frame {
                        padding: 10px;
                    }

                    .tab-button {
                        padding: 8px 15px;
                    }

                    .tab-content {
                        padding: 10px;
                    }
                }

                .button-group {
                    display: flex;
                    gap: 10px;
                }
                
                .vscode-button {
                    display: flex;
                    align-items: center;
                    gap: 5px;
                    background-color: #007ACC;
                    color: white;
                    border: none;
                    border-radius: 4px;
                    padding: 5px 10px;
                    font-size: 12px;
                    cursor: pointer;
                    text-decoration: none;
                    transition: background-color 0.2s;
                }
                
                .vscode-button:hover {
                    background-color: #005A9E;
                    text-decoration: none;
                    color: white;
                }

                .copy-button {
                    display: flex;
                    align-items: center;
                    gap: 5px;
                    background-color: #6c757d;
                    color: white;
                    border: none;
                    border-radius: 4px;
                    padding: 5px 10px;
                    font-size: 12px;
                    cursor: pointer;
                    text-decoration: none;
                }

                .copy-button:hover {
                    background-color: #5a6268;
                }

                /* PHP.ini comment lines - display as block so they can be fully hidden */
                .ini-comment {
                    display: block;
                    color: #6a737d;
                }

                .ini-comment.hidden {
                    display: none !important;
                }
';
    }

    /** Diagnose bij een databasefout (oorzaak, oplossing, stappen) en de laatst uitgevoerde SQL. */
    protected static function renderErrorDiagnostics(\Throwable $exception): void
    {
        // Show database diagnostics if applicable
        $diagnostics = self::getDatabaseDiagnostics($exception);
        if ($diagnostics) {
            echo '
                <div class="card eh-diagnostics-card">
                    <div class="card-header eh-diagnostics-header">
                        <span class="eh-diagnostics-title">⚠️ ' . htmlspecialchars($diagnostics['title']) . '</span>
                    </div>
                    <div class="card-body">
                        <p class="eh-diagnostics-problem">' . htmlspecialchars($diagnostics['problem']) . '</p>';

            if (!empty($diagnostics['likely_causes'])) {
                echo '
                        <h4 class="eh-diagnostics-section-title">Likely Causes:</h4>
                        <ul class="eh-diagnostics-list">';
                foreach ($diagnostics['likely_causes'] as $cause) {
                    echo '<li>' . htmlspecialchars($cause) . '</li>';
                }
                echo '</ul>';
            }

            if (!empty($diagnostics['solutions'])) {
                echo '<h4 class="eh-diagnostics-section-title">Solutions:</h4>';
                foreach ($diagnostics['solutions'] as $solution) {
                    echo '
                        <div class="eh-solution-box">
                            <span class="error-handler__strong eh-solution-title">' . htmlspecialchars($solution['title']) . '</span>
                            <ol class="eh-solution-steps">';
                    foreach ($solution['steps'] as $step) {
                        echo '<li>' . htmlspecialchars($step) . '</li>';
                    }
                    echo '</ol>
                        </div>';
                }
            }

            if (!empty($diagnostics['verification'])) {
                echo '
                        <h4 class="eh-diagnostics-section-title">Verification:</h4>
                        <ul class="eh-diagnostics-list">';
                foreach ($diagnostics['verification'] as $verify) {
                    echo '<li><code class="eh-verification-code">' . htmlspecialchars($verify) . '</code></li>';
                }
                echo '</ul>';
            }

            if (!empty($diagnostics['additional_info'])) {
                echo '
                        <h4 class="eh-diagnostics-section-title">Additional Info:</h4>
                        <ul class="eh-additional-info">';
                foreach ($diagnostics['additional_info'] as $info) {
                    echo '<li class="eh-additional-info-item">' . htmlspecialchars($info) . '</li>';
                }
                echo '</ul>';
            }

            echo '
                    </div>
                </div>';
        }

        // Show SQL Query card if there's a last SQL from Database class
        $lastSQL = '';
        if (class_exists('\\App\\Library\\Database')) {
            $lastSQL = \App\Library\Database::getLastSQL();
        }
        if (!empty($lastSQL)) {
            echo '
                <div class="card">
                    <div class="card-header">
                        <span>SQL Query</span>
                        <button onclick="copySQL()" class="copy-button" title="Copy SQL to clipboard">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                            </svg>
                            Copy
                        </button>
                    </div>
                    <div class="card-body">
                        <pre id="sql-query" style="white-space: pre-wrap; word-wrap: break-word; background: #f8f9fa; padding: 15px; border-radius: 4px; font-family: monospace; font-size: 13px; overflow-x: auto; max-height: 400px; overflow-y: auto;">' . htmlspecialchars($lastSQL) . '</pre>
                    </div>
                </div>
                <script>
                function copySQL() {
                    var sql = document.getElementById("sql-query").innerText;
                    cmaCopyToClipboard(sql).then(function() {
                        var btn = document.querySelector(".copy-button");
                        var originalText = btn.innerHTML;
                        btn.innerHTML = "Copied!";
                        setTimeout(function() { btn.innerHTML = originalText; }, 2000);
                    });
                }
                </script>';
        }
    }

    /** De kaart met de broncode rond de foutregel. */
    protected static function renderErrorSourceCard($file, $line, $fileContents, bool $isLocalEnvironment): void
    {
        echo '
                <div class="card">
                    <div class="card-header">
                        Source Code
                        <div class="button-group">
                            ' . ($isLocalEnvironment ? '
                            <a href="vscode://file/' . str_replace('+', '%20', urlencode($file)) . ':' . $line . '" class="vscode-button">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M16 18l6-6-6-6"></path>
                                    <path d="M8 6l-6 6 6 6"></path>
                                </svg>
                                Open in VS Code
                            </a>' : '') . '
                            <button onclick="askClaudeHelp();" class="claude-button eh-claude-button">
                                <svg width="16" height="16" viewBox="0 0 50 50" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M37.5 9.5C36 3.625 29.5009 0 22.2502 0C12.875 0 5 7.625 5 17.0007C5 17.25 5 17.5 5.02376 17.75C1.64581 19 1.96227e-06 22.5 1.96227e-06 25.75C1.96227e-06 31.0004 4.00002 35 9.25015 35L37.5 34.9998C44.125 34.9998 50 29.125 50 22.5C50 15.8752 44.125 10 37.5 10" />
                                    <path d="M28.9098 20.5442C28.7391 19.6768 28.4293 18.7731 28.0012 17.8859C26.5211 15.0813 23.7089 13.3134 20.7032 13.3134C20.4632 13.3134 20.242 13.3452 20.0049 13.3708L19.994 13.3723C19.7675 13.3979 19.5434 13.4235 19.3183 13.4651C18.6344 13.5947 18.0053 13.8026 17.3949 14.0681C15.9272 14.7136 14.6822 15.8066 13.7848 17.2323C12.9033 18.633 12.42 20.2746 12.42 21.9913C12.42 22.7154 12.5039 23.4347 12.6705 24.1445C12.8442 24.889 13.1218 25.6161 13.4973 26.3103C14.3035 27.7965 15.5791 29.0129 17.1234 29.7646C18.1977 30.2872 19.3507 30.5551 20.5273 30.5551C20.586 30.5551 20.644 30.5507 20.7028 30.5462L20.7032 30.5461H20.7039L20.7064 30.5459C20.7659 30.5413 20.8252 30.5368 20.8847 30.5297C20.8872 30.5288 20.8906 30.5288 20.8932 30.5288C21.008 30.5159 21.112 30.5005 21.2187 30.4825L21.2201 30.482C21.3233 30.4647 21.4265 30.4423 21.5282 30.4175L21.5296 30.4171C22.1172 30.2911 22.6767 30.0929 23.2104 29.813C25.4462 28.7423 27.0928 26.5636 27.6747 23.8794C27.9039 22.7918 27.908 21.6573 27.6788 20.5432L28.9091 20.5434L28.9098 20.5442ZM25.4358 23.3588L25.4349 23.3574C24.7918 25.1485 23.251 26.5321 21.409 27.0785H21.408C21.0022 27.2068 20.5769 27.2712 20.1504 27.2712C19.9542 27.2712 19.7567 27.251 19.5558 27.2117C18.7354 27.0597 17.9693 26.6879 17.3393 26.116C16.6998 25.5458 16.2216 24.8046 15.9628 23.9809C15.8577 23.6424 15.7902 23.2969 15.758 22.9462C15.7387 22.7352 15.7295 22.5244 15.7295 22.3109C15.7295 20.772 16.4127 19.3572 17.5641 18.4402C18.4053 17.7783 19.4334 17.413 20.5041 17.413C22.6088 17.413 24.4676 18.6829 25.2158 20.5743C25.4238 21.1022 25.5382 21.6541 25.5561 22.2211C25.5732 22.6037 25.5371 22.9914 25.4358 23.3588Z" fill="white" />
                                </svg>
                                Ask Claude
                            </button>
                        </div>
                    </div>
                     
                    <div class="card-body">
                        <pre id="source-code"><code>';
            echo '<div class="code-context">';
            echo '<div class="line-numbers">';
            foreach ($fileContents as $lineNumber => $content) {
                echo $lineNumber . "\n";
            }
            echo '</div>';
            echo '<div class="code-content">';
            foreach ($fileContents as $lineNumber => $content) {
                if ($lineNumber === $line) {
                    echo '<div class="error-line">' . htmlspecialchars($content) . '</div><br>';
                } else {
                    echo htmlspecialchars($content);
                }
            }
            echo '</div>';
            echo '</div>';
            echo '</code></pre>
                    </div>
                </div>
           ';
    }

    /** Het debugpaneel met tabbladen (stack, request, server, cookies, sessie, ODBC, php.ini, phpinfo, omgeving, logs); alleen buiten de CLI. */
    protected static function renderErrorDebugPanel(bool $isLocalEnvironment, \Throwable $exception): void
    {
        // Show tabs for request, server, environment, ODBC sources and logs
        if (PHP_SAPI !== 'cli') {
            self::renderDebugTabButtons();

            self::renderDebugStackTab($exception);

            self::renderDebugRequestTab();

            self::renderDebugServerTab();

            self::renderDebugCookiesTab();

            self::renderDebugSessionTab();

            self::renderDebugOdbcTab();

            self::renderDebugPhpIniTab($isLocalEnvironment);

            self::renderDebugPhpInfoTab();

            self::renderDebugEnvFileTab();

            self::renderDebugDbTestTab();

            self::renderDebugFilesystemTab();

            self::renderDebugLogsTab();
        }
    }

    /** De kop van het debugpaneel, de tabknoppen en het begin van het eerste tabblad. */
    protected static function renderDebugTabButtons(): void
    {
            echo '<div class="card-header">
                        Debug information </div>
                  <div class="card">
                    <div class="tab-buttons">
                        <button class="tab-button active" onclick="showTab(\'stack\');" data-tab="stack">Call Stack</button>
                        <button class="tab-button" onclick="showTab(\'request\');" data-tab="request">Request</button>
                        <button class="tab-button" onclick="showTab(\'server\');" data-tab="server">Server</button>
                        <button class="tab-button" onclick="showTab(\'cookies\');" data-tab="cookies">Cookies</button>
                        <button class="tab-button" onclick="showTab(\'session\');" data-tab="session">Session</button>
                        <button class="tab-button" onclick="showTab(\'odbc\');" data-tab="odbc">ODBC Sources</button>
                        <button class="tab-button" onclick="showTab(\'phpini\');" data-tab="phpini">PHP.ini</button>
                        <button class="tab-button" onclick="showTab(\'phpinfo\');" data-tab="phpinfo">PHP Info</button>';
                        
            // Add logs tab if in development mode and log file exists
            if (self::$config['environment'] === 'development' && 
                self::$config['error_log_file'] && 
                file_exists(self::$config['error_log_file'])) {
                echo '<button class="tab-button" onclick="showTab(\'logs\');" data-tab="logs">Log Entries</button>';
            }
                        
            echo '</div>

                    <div class="tab-content eh-tab-content-visible active" id="stack-tab">
                        <table class="request-data">
                            <tr>
                                <th class="eh-stack-frame-number">#</th>
                                <th>Call</th>
                                <th>File</th>
                                <th class="eh-stack-line-number">Line</th>
                            </tr>';
    }

    /** Tabblad Call Stack: de frames van de exception. */
    protected static function renderDebugStackTab(\Throwable $exception): void
    {
                        // Get stack trace frames
                        $frames = self::getTraceFrames($exception);
                        
                        // Display each frame
                        foreach ($frames as $index => $frame) {
                            $file = isset($frame["file"]) ? htmlspecialchars($frame["file"]) : "[internal function]";
                            $line = isset($frame["line"]) ? $frame["line"] : "";
                            
                            // Format function call
                            $call = "";
                            if (isset($frame["class"])) {
                                $call .= '<span class="eh-stack-call-class">' . htmlspecialchars($frame["class"]) . '</span>';
                                $call .= '<span class="eh-stack-call-type">' . htmlspecialchars($frame["type"]) . '</span>';
                            }
                            
                            if (isset($frame["function"])) {
                                $call .= '<span class="eh-stack-call-function">' . htmlspecialchars($frame["function"]) . '</span>';
                                $call .= '(';
                                
                                // Add function arguments if available
                                if (isset($frame["args"]) && is_array($frame["args"])) {
                                    $args = [];
                                    foreach ($frame["args"] as $arg) {
                                        if (is_scalar($arg)) {
                                            // Format scalar arguments
                                            if (is_string($arg)) {
                                                if (strlen($arg) > 50) {
                                                    $args[] = '"' . htmlspecialchars(substr($arg, 0, 47)) . '..."';
                                                } else {
                                                    $args[] = '"' . htmlspecialchars($arg) . '"';
                                                }
                                            } elseif (is_bool($arg)) {
                                                $args[] = $arg ? 'true' : 'false';
                                            } elseif (is_null($arg)) {
                                                $args[] = 'null';
                                            } else {
                                                $args[] = htmlspecialchars((string)$arg);
                                            }
                                        } elseif (is_array($arg)) {
                                            $args[] = 'Array(' . count($arg) . ')';
                                        } elseif (is_object($arg)) {
                                            $args[] = get_class($arg) . ' Object';
                                        } elseif (is_resource($arg)) {
                                            $args[] = get_resource_type($arg) . ' Resource';
                                        } else {
                                            $args[] = 'unknown';
                                        }
                                    }
                                    
                                    $call .= implode(', ', $args);
                                }
                                
                                $call .= ')';
                            }
                            
                            // Determine if this is vendor code
                            $isVendor = strpos($file, '/vendor/') !== false;
                            $rowClass = $isVendor ? 'class="eh-stack-vendor-row"' : '';
                            
                            // Open file in VS Code if local environment
                            $vsCodeLink = '';
                            if (self::isLocalEnvironment() && $file !== "[internal function]") {
                                $encodedPath = str_replace('+', '%20', urlencode($file));
                                $vsCodeLink = '<a href="vscode://file/' . $encodedPath . ':' . $line . '" 
                                           class="eh-vscode-link" 
                                           title="Open in VS Code">
                                            <span class="eh-vscode-icon">&#9998;</span>
                                        </a>';
                            }
                            
                            echo '<tr ' . $rowClass . '>
                                  <td class="eh-stack-frame-number">' . $index . '</td>
                                  <td>' . $call . '</td>
                                  <td>' . $file . $vsCodeLink . '</td>
                                  <td class="eh-stack-line-number">' . $line . '</td>
                                  </tr>';
                        }
    }

    /** Tabblad Request: $_GET en $_POST. */
    protected static function renderDebugRequestTab(): void
    {
                        echo '</table>
                    </div>

                    <div class="tab-content eh-tab-content-hidden" id="request-tab">
                        <table class="request-data">
                            <tr>
                                <th>Parameter</th>
                                <th>Value</th>
                            </tr>';

            // Show GET parameters
            foreach ($_GET as $key => $value) {
                $formattedValue = is_array($value) ? json_encode($value) : $value;
                echo '<tr>
                        <td><span class="error-handler__strong">$_GET[\'' . htmlspecialchars($key) . '\']</span></td>
                        <td>' . htmlspecialchars((string)$formattedValue) . '</td>
                      </tr>';
            }

            // Show POST parameters
            foreach ($_POST as $key => $value) {
                $formattedValue = is_array($value) ? json_encode($value) : $value;
                echo '<tr>
                        <td><span class="error-handler__strong">$_POST[\'' . htmlspecialchars($key) . '\']</span></td>
                        <td>' . htmlspecialchars((string)$formattedValue) . '</td>
                      </tr>';
            }
    }

    /** Tabblad Server: $_SERVER. */
    protected static function renderDebugServerTab(): void
    {
            echo '</table>
                    </div>

                    <div class="tab-content eh-tab-content-hidden" id="server-tab">
                        <table class="request-data">
                            <tr>
                                <th>Parameter</th>
                                <th>Value</th>
                            </tr>';

            // Show SERVER variables
            foreach ($_SERVER as $key => $value) {
                if (!is_array($value) && !is_object($value)) {
                    echo '<tr>
                            <td><span class="error-handler__strong">$_SERVER[\'' . htmlspecialchars($key) . '\']</span></td>
                            <td>' . htmlspecialchars((string)$value) . '</td>
                          </tr>';
                }
            }
    }

    /** Tabblad Cookies. */
    protected static function renderDebugCookiesTab(): void
    {
            echo '</table>
                    </div>

                    <div class="tab-content eh-tab-content-hidden" id="cookies-tab">
                        <table class="request-data">
                            <tr>
                                <th>Parameter</th>
                                <th>Value</th>
                            </tr>';

            // Show COOKIE variables
            if (!empty($_COOKIE)) {
                foreach ($_COOKIE as $key => $value) {
                    $formattedValue = is_array($value) ? json_encode($value) : $value;
                    echo '<tr>
                            <td><span class="error-handler__strong">$_COOKIE[\'' . htmlspecialchars($key) . '\']</span></td>
                            <td>' . htmlspecialchars((string)$formattedValue) . '</td>
                          </tr>';
                }
            } else {
                echo '<tr><td colspan="2">No cookies found</td></tr>';
            }
    }

    /** Tabblad Session. */
    protected static function renderDebugSessionTab(): void
    {
            echo '</table>
                    </div>

                    <div class="tab-content eh-tab-content-hidden" id="session-tab">
                        <table class="request-data">
                            <tr>
                                <th>Parameter</th>
                                <th>Value</th>
                            </tr>';

            // Show SESSION variables
            if (isset($_SESSION) && !empty($_SESSION)) {
                foreach ($_SESSION as $key => $value) {
                    $formattedValue = is_array($value) ? json_encode($value) : (is_object($value) ? get_class($value) : $value);
                    echo '<tr>
                            <td><span class="error-handler__strong">$_SESSION[\'' . htmlspecialchars($key) . '\']</span></td>
                            <td>' . htmlspecialchars((string)$formattedValue) . '</td>
                          </tr>';
                }
            } else {
                echo '<tr><td colspan="2">No session data found or session not started</td></tr>';
            }
    }

    /** Tabblad ODBC: databronnen, drivers en de beschikbare ODBC/PDO-functies. */
    protected static function renderDebugOdbcTab(): void
    {
            echo '</table>
                    </div>
                    
                    <div class="tab-content eh-tab-content-hidden" id="odbc-tab">
                        <table class="request-data">
                            <tr>
                                <th>ODBC Driver / Source</th>
                                <th>Type</th>
                                <th>Version</th>
                                <th>File</th>
                            </tr>';
                            
                            // Get ODBC sources and drivers
                            $odbcSources = [];
                            $odbcDrivers = [];
                            
                            // PHP 8.4+ requires an actual connection for odbc_data_source
                            if (function_exists('odbc_data_source') && version_compare(PHP_VERSION, '8.4.0', '<')) {
                                // Only try to get ODBC sources in PHP versions before 8.4
                                try {
                                    // 2 = SQL_FETCH_ALL
                                    $odbcSources = odbc_data_source(null, 2);
                                } catch (\Throwable $e) {
                                    // Silently fail
                                }
                            }
                            
                            if (function_exists('odbc_drivers')) {
                                $odbcDrivers = odbc_drivers();
                            }
                            
                            // Show ODBC sources
                            if (!empty($odbcSources)) {
                                foreach ($odbcSources as $name => $type) {
                                    echo '<tr>
                                            <td><span class="error-handler__strong">' . htmlspecialchars($name) . '</span></td>
                                            <td>' . htmlspecialchars($type) . '</td>
                                            <td>-</td>
                                            <td>-</td>
                                          </tr>';
                                }
                            }
                            
                            // Show ODBC drivers
                            if (!empty($odbcDrivers)) {
                                foreach ($odbcDrivers as $driver) {
                                    $driverInfo = '-';
                                    $driverFile = '-';
                                    $driverVersion = '-';
                                    
                                    // Get additional driver info
                                    if (function_exists('phpinfo') && preg_match('/([^\[]*)\s?(\[(.*)\])?/', $driver, $matches)) {
                                        $driverName = trim($matches[1]);
                                        $driverInfo = isset($matches[3]) ? $matches[3] : '';
                                        
                                        // Try to extract version from driver info
                                        if (preg_match('/version\s*[=:]\s*([0-9.]+)/i', $driverInfo, $vMatches)) {
                                            $driverVersion = $vMatches[1];
                                        }
                                        
                                        // Windows-specific: try to get driver DLL file
                                        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                                            if (preg_match('/dll\s*[=:]\s*([^\s,;]+)/i', $driverInfo, $fMatches)) {
                                                $driverFile = $fMatches[1];
                                            }
                                        }
                                    }
                                    
                                    echo '<tr>
                                            <td><span class="error-handler__strong">' . htmlspecialchars($driver) . '</span></td>
                                            <td>Driver</td>
                                            <td>' . htmlspecialchars($driverVersion) . '</td>
                                            <td>' . htmlspecialchars($driverFile) . '</td>
                                          </tr>';
                                }
                            }
                            
                            if (empty($odbcSources) && empty($odbcDrivers)) {
                                echo '<tr><td colspan="4">No ODBC sources or drivers found</td></tr>';
                            }
                            
                            echo '</table>
                                  <div class="eh-info-box">
                                    <span class="error-handler__strong">PHP ODBC Functions:</span>
                                    <ul>';
                                    
                            $odbcFunctions = [
                                'odbc_connect' => 'Connect to ODBC data source',
                                'odbc_data_source' => 'Return information about available DSNs',
                                'odbc_drivers' => 'List available ODBC drivers',
                                'odbc_exec' => 'Execute SQL statement',
                                'PDO::__construct' => 'PDO constructor with ODBC support',
                            ];
                            
                            $pdoAvailable = class_exists('\\PDO');
                            $pdoOdbcAvailable = false;
                            
                            if ($pdoAvailable) {
                                $pdoDrivers = \PDO::getAvailableDrivers();
                                $pdoOdbcAvailable = in_array('odbc', $pdoDrivers);
                            }
                            
                            foreach ($odbcFunctions as $function => $description) {
                                $available = function_exists($function) || 
                                            (strpos($function, '::') !== false && 
                                             class_exists(explode('::', $function)[0]));
                                
                                $status = $available ? 
                                    '<span class="eh-status-available">Available</span>' : 
                                    '<span class="eh-status-unavailable">Not Available</span>';
                                
                                echo '<li><code>' . htmlspecialchars($function) . '</code> - ' . 
                                     htmlspecialchars($description) . ' (' . $status . ')</li>';
                            }
                            
                            echo '</ul>';
                                    
                            // Display PDO drivers and connection examples
                            if ($pdoAvailable) {
                                echo '<span class="error-handler__strong">PDO Drivers Available:</span><br>';
                                echo '<code>' . implode(', ', \PDO::getAvailableDrivers()) . '</code><br><br>';
                            }
                            
                            // Show PDO ODBC connection examples if available
                            if ($pdoOdbcAvailable) {
                                echo '<span class="error-handler__strong">PDO ODBC Connection Examples:</span>
                                <pre><code>// DSN-less connection to MS Access
$dsn = "odbc:Driver={Microsoft Access Driver (*.mdb, *.accdb)};DBQ=C:/path/to/database.accdb";
$pdo = new PDO($dsn, "", "");

// Connection using ODBC DSN
$dsn = "odbc:DSN=YourDSNName";
$pdo = new PDO($dsn, "username", "password");

// DSN-less connection to SQL Server
$dsn = "odbc:Driver={SQL Server};Server=ServerName;Database=DatabaseName";
$pdo = new PDO($dsn, "username", "password");</code></pre>';
                            } elseif (!$pdoOdbcAvailable && $pdoAvailable) {
                                echo '<div class="eh-warning"><span class="error-handler__strong">Warning:</span> PDO is available, but the ODBC driver is not enabled. Enable the PDO_ODBC extension in php.ini to use PDO with ODBC.</div>';
                            } else {
                                echo '<div class="eh-warning"><span class="error-handler__strong">Warning:</span> PDO is not available. Enable the PDO and PDO_ODBC extensions in php.ini.</div>';
                            }
                                    
                            echo '
                                </div>
                    </div>';
    }

    /** Tabblad PHP.ini: het geladen bestand, de belangrijke directives en de extensies. */
    protected static function renderDebugPhpIniTab(bool $isLocalEnvironment): void
    {
                    // PHP.ini tab content
                    echo '<div class="tab-content" id="phpini-tab">
                            <div class="eh-section-header">
                                <div>
                                    <span class="error-handler__strong">PHP.ini File:</span> ';
                    
                    // Get loaded php.ini file
                    $iniFile = php_ini_loaded_file();
                    $iniScanDir = php_ini_scanned_files();
                    
                    if ($iniFile) {
                        echo htmlspecialchars($iniFile);
                    } else {
                        echo '<span class="eh-warning">No php.ini file loaded</span>';
                    }
                    
                    echo '</div>
                                <div class="button-group eh-button-group">';

                                    // Add checkbox to hide comments
                                    echo '<label class="eh-checkbox-label">
                                        <input type="checkbox" id="hideCommentsCheckbox" checked onchange="toggleComments()" class="eh-checkbox">
                                        <span class="eh-checkbox-text">Hide comments</span>
                                    </label>';

                                    // Add VS Code button if ini file exists and running locally
                                    if ($isLocalEnvironment && $iniFile && file_exists($iniFile)) {
                                        // Make sure spaces in paths are properly encoded
                                        $encodedPath = str_replace('+', '%20', urlencode($iniFile));
                                        echo '<a href="vscode://file/' . $encodedPath . '" class="vscode-button eh-vscode-button">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M16 18l6-6-6-6"></path>
                                                <path d="M8 6l-6 6 6 6"></path>
                                            </svg>
                                            Open in VS Code
                                        </a>';
                                    }

                                echo '</div>
                            </div>';
                    
                    // Show additional ini scan dir if available
                    if ($iniScanDir) {
                        echo '<div class="eh-info-box-border">
                                <span class="error-handler__strong">Additional .ini files scan directory:</span> ' . str_replace("\n", '<br>', htmlspecialchars($iniScanDir)) . '
                              </div>';
                    }
                    
                    // Display php.ini content
                    echo '<pre id="php-ini-content" class="eh-phpini-content">';
                    
                    // Try to load php.ini content
                    if ($iniFile && file_exists($iniFile)) {
                        try {
                            // Check if we can actually read the file
                            if (!is_readable($iniFile)) {
                                echo '<div style="color: #d9534f; margin-bottom: 10px;">
                                    <span class="error-handler__strong">Warning:</span> php.ini file exists but is not readable. This may be due to file permissions.
                                    <ul>
                                        <li>File: ' . htmlspecialchars($iniFile) . '</li>
                                        <li>Permissions: ' . substr(sprintf('%o', fileperms($iniFile)), -4) . '</li>
                                        <li>Owner: ' . (function_exists('posix_getpwuid') ? posix_getpwuid(fileowner($iniFile))['name'] : fileowner($iniFile)) . '</li>
                                    </ul>
                                    Using alternative method to display PHP configuration...
                                </div>';
                                
                                // Alternative method - use ini_get_all() to show current values
                                $iniValues = ini_get_all();
                                ksort($iniValues);
                                
                                foreach ($iniValues as $directive => $info) {
                                    echo '<span class="eh-ini-directive">' . htmlspecialchars($directive) . '</span>=<span class="eh-ini-value">' . htmlspecialchars($info['local_value']) . '</span>' . "\n";
                                }
                            } else {
                                // Normal file reading
                                $iniContent = file_get_contents($iniFile);
                                
                                // Check if we got content
                                if ($iniContent === false) {
                                    throw new \Exception("file_get_contents returned false");
                                }
                                
                                $lines = explode("\n", $iniContent);
                                
                                foreach ($lines as $line) {
                                    $line = htmlspecialchars($line);
                                    $trimmedLine = trim($line);

                                    // Colorize comments (add class for toggling)
                                    if (strpos($trimmedLine, ';') === 0) {
                                        echo '<span class="ini-comment eh-ini-comment">' . $line . "\n" . '</span>';
                                    }
                                    // Skip empty lines when comments are hidden
                                    elseif ($trimmedLine === '') {
                                        echo '<span class="ini-comment">' . "\n" . '</span>';
                                    }
                                    // Colorize section headers
                                    elseif (preg_match('/^\[.*\]/', $trimmedLine)) {
                                        echo '<span class="eh-ini-section">' . $line . '</span>' . "\n";
                                    }
                                    // Colorize directives
                                    elseif (preg_match('/^[a-z0-9_\-\.]+\s*=/', $trimmedLine)) {
                                        // Split into directive name and value
                                        $parts = explode('=', $line, 2);
                                        if (count($parts) === 2) {
                                            $directive = $parts[0];
                                            $value = $parts[1];

                                            echo '<span class="eh-ini-directive">' . $directive . '</span>=<span class="eh-ini-value">' . $value . '</span>' . "\n";
                                        } else {
                                            echo $line . "\n";
                                        }
                                    } else {
                                        echo $line . "\n";
                                    }
                                }
                            }
                        } catch (\Throwable $e) {
                            echo '<div style="color: #d9534f; margin-bottom: 10px;">
                                <span class="error-handler__strong">Error reading php.ini file:</span> ' . htmlspecialchars($e->getMessage()) . '
                            </div>';
                            
                            // Fallback to showing active PHP settings
                            echo '<div style="margin-top: 10px;">Showing current PHP settings instead:</div>';
                            $iniValues = ini_get_all();
                            ksort($iniValues);
                            
                            foreach ($iniValues as $directive => $info) {
                                echo '<span class="eh-ini-directive">' . htmlspecialchars($directive) . '</span>=<span class="eh-ini-value">' . htmlspecialchars($info['local_value']) . '</span>' . "\n";
                            }
                        }
                    } else {
                        echo "<div style=\"color: #d9534f;\">php.ini file not found at " . htmlspecialchars($iniFile ?: 'unknown location') . ".</div>";
                        
                        // Show current PHP settings instead
                        echo '<div style="margin-top: 10px;">Showing current PHP settings instead:</div>';
                        $iniValues = ini_get_all();
                        ksort($iniValues);
                        
                        foreach ($iniValues as $directive => $info) {
                            echo '<span class="eh-ini-directive">' . htmlspecialchars($directive) . '</span>=<span class="eh-ini-value">' . htmlspecialchars($info['local_value']) . '</span>' . "\n";
                        }
                    }
                    
                    echo '</pre>';
                    
                    // Important directives section
                    echo '<div class="eh-info-box-border">
                            <span class="error-handler__strong">Important Directives:</span>
                            <table class="request-data" style="margin-top: 10px;">
                                <tr>
                                    <th style="width: 30%;">Directive</th>
                                    <th>Value</th>
                                </tr>';
                    
                    $importantDirectives = [
                        'memory_limit' => 'Memory limit for PHP scripts',
                        'upload_max_filesize' => 'Maximum allowed upload file size',
                        'post_max_size' => 'Maximum POST data size',
                        'max_execution_time' => 'Maximum script execution time',
                        'display_errors' => 'Display errors on screen',
                        'error_reporting' => 'Error reporting level',
                        'date.timezone' => 'Default timezone',
                        'disable_functions' => 'Disabled functions',
                        'extension_dir' => 'Extension directory',
                        'include_path' => 'Include path for PHP files',
                        'pdo.dsn.*' => 'PDO DSN configuration',
                        'session.save_path' => 'Session save path',
                        'session.gc_maxlifetime' => 'Session lifetime'
                    ];
                    
                    foreach ($importantDirectives as $directive => $description) {
                        $value = ini_get($directive);
                        // Handle wildcard directive patterns
                        if (strpos($directive, '*') !== false) {
                            $pattern = str_replace('*', '.*', $directive);
                            $allIniSettings = ini_get_all();
                            $matchingSettings = [];
                            
                            foreach ($allIniSettings as $settingName => $settingData) {
                                if (preg_match('/^' . $pattern . '$/i', $settingName)) {
                                    $matchingSettings[$settingName] = $settingData['local_value'];
                                }
                            }
                            
                            // Display matching settings
                            if (!empty($matchingSettings)) {
                                foreach ($matchingSettings as $settingName => $settingValue) {
                                    echo '<tr>
                                            <td><span class="error-handler__strong">' . htmlspecialchars($settingName) . '</span><br><small>' . htmlspecialchars($description) . '</small></td>
                                            <td>' . htmlspecialchars($settingValue ?: '(not set)') . '</td>
                                          </tr>';
                                }
                            } else {
                                echo '<tr>
                                        <td><span class="error-handler__strong">' . htmlspecialchars($directive) . '</span><br><small>' . htmlspecialchars($description) . '</small></td>
                                        <td><span class="error-handler__em">No matching settings found</span></td>
                                      </tr>';
                            }
                        } else {
                            echo '<tr>
                                    <td><span class="error-handler__strong">' . htmlspecialchars($directive) . '</span><br><small>' . htmlspecialchars($description) . '</small></td>
                                    <td>' . htmlspecialchars($value ?: '(not set)') . '</td>
                                  </tr>';
                        }
                    }
                    
                    echo '</table>
                          </div>
                          
                          <div class="eh-info-box-border">
                            <span class="error-handler__strong">Loaded Extensions:</span><br>
                            <div style="margin-top: 5px; line-height: 1.8;">';
                    
                    $extensions = get_loaded_extensions();
                    sort($extensions);
                    
                    foreach ($extensions as $extension) {
                        echo '<span class="eh-extension-badge">' . 
                             htmlspecialchars($extension) . '</span>';
                    }
                    
                    echo '</div>
                          </div>
                        </div>';
    }

    /** Tabblad PHP Info: phpinfo() in de opmaak van de foutpagina. */
    protected static function renderDebugPhpInfoTab(): void
    {
                    // PHP Info tab content with custom styling
                    echo '<div class="tab-content" id="phpinfo-tab">
                            <div class="eh-phpinfo-header">
                                <span class="error-handler__strong">PHP Version:</span> ' . htmlspecialchars(PHP_VERSION) . '
                                <span class="eh-phpinfo-header-item"><span class="error-handler__strong">Zend Engine Version:</span> ' . htmlspecialchars(zend_version()) . '</span>
                                <span class="eh-phpinfo-header-item"><span class="error-handler__strong">Server API:</span> ' . htmlspecialchars(PHP_SAPI) . '</span>
                            </div>
                            <div id="phpinfo-content" class="eh-phpinfo-content">';
                    
                    // Capture phpinfo output
                    ob_start();
                    phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES | INFO_ENVIRONMENT | INFO_VARIABLES);
                    $phpinfo = ob_get_clean();
                    
                    // Extract the body content
                    if (preg_match('/<body[^>]*>(.*)<\/body>/s', $phpinfo, $matches)) {
                        $phpinfoBody = $matches[1];
                        
                        // Clean up and apply our own styling
                        $phpinfoBody = preg_replace('/<style[^>]*>.*?<\/style>/s', '', $phpinfoBody);
                        $phpinfoBody = preg_replace('/<img[^>]*>/s', '', $phpinfoBody);
                        
                        // Replace phpinfo tables with our styled tables
                        $phpinfoBody = str_replace('<table', '<table class="request-data"', $phpinfoBody);
                        
                        // Replace section headers
                        $phpinfoBody = preg_replace('/<h2([^>]*)>(.*?)<\/h2>/s', '<h3 style="background-color: #f5f5f5; padding: 10px; margin-top: 20px; border-radius: 4px;">$2</h3>', $phpinfoBody);
                        
                        // Output the cleaned content
                        echo $phpinfoBody;
                    } else {
                        echo '<div class="eh-warning"><span class="error-handler__strong">Error:</span> Unable to parse phpinfo() output.</div>';
                    }
                    
                    echo '</div>
                        </div>';
    }

    /** Tabblad .env: de omgevingsbestanden (met verborgen waarden). */
    protected static function renderDebugEnvFileTab(): void
    {
                    // Add diagnostics tab group specifically for tests
                    echo '<div class="card eh-diagnostics-card-mt">
                            <div class="card-header">
                                <span class="error-handler__strong">Diagnostics & Tests</span>
                            </div>
                            <div class="tab-buttons">
                                <button class="tab-button" onclick="showTab(\'env-file\');" data-tab="env-file">Environment File</button>
                                <button class="tab-button active" onclick="showTab(\'db-test\');" data-tab="db-test">Database Tests</button>
                                <button class="tab-button" onclick="showTab(\'filesystem\');" data-tab="filesystem">File System Status</button>
                            </div>
                            

                            <div class="tab-content eh-tab-content-hidden" id="env-file-tab">
                                <div class="eh-section-header">
                                    <div>';
                    
                    // SECURITY GATE: the .env holds secrets, so its content is only
                    // ever shown when the T (test) environment is active OR a CMA
                    // user is logged in (per policy — that includes production).
                    // Fail closed: any doubt → do not disclose.
                    $showEnv = false;
                    try {
                        $omg = class_exists('\\App\\Library\\Application')
                            ? strtoupper((string) \App\Library\Application::get('omgeving', ''))
                            : strtoupper((string) ($GLOBALS['_app_env'] ?? ''));
                        $loggedIn = class_exists('\\Cma\\SecurityHelper') && \Cma\SecurityHelper::isLoggedIn();
                        $showEnv = ($omg === 'T') || $loggedIn;
                    } catch (\Throwable $e) {
                        $showEnv = false;
                    }

                    if (!$showEnv) {
                        echo '<div class="eh-warning">De inhoud van het .env-bestand is verborgen. '
                            . 'Deze is alleen zichtbaar op de T-omgeving of voor een ingelogde CMA-gebruiker.</div>';
                        echo '</div>
                                </div>';
                    } else {
                        // The ACTIVE .env is the single file bootstrap actually loaded
                        // (single-file model). Show THAT one — not every stray .env* on
                        // disk. $GLOBALS['_env_file'] is set by Bootstrap::detectAndLoadEnv.
                        $projectRoot = realpath(__DIR__ . '/../..');
                        $activeEnvFile = '';
                        $envName = (string) ($GLOBALS['_env_file'] ?? '');
                        if ($projectRoot && $envName !== '' && is_file($projectRoot . '/' . $envName)) {
                            $activeEnvFile = $projectRoot . '/' . $envName;
                        }

                        // Also list any other .env* files present (names only), so it's
                        // clear which one is live when several exist.
                        $envFiles = [];
                        foreach ([$projectRoot, realpath(__DIR__ . '/..')] as $dir) {
                            if ($dir && is_dir($dir)) {
                                $files = glob($dir . '/.env*');
                                if (is_array($files)) {
                                    foreach ($files as $file) {
                                        if (is_file($file) && !preg_match('/\.example$/i', $file)) {
                                            $envFiles[] = $file;
                                        }
                                    }
                                }
                            }
                        }
                        $envFiles = array_unique($envFiles);

                        // Fall back to the first found file if bootstrap didn't record one.
                        if ($activeEnvFile === '' && !empty($envFiles)) {
                            $activeEnvFile = $envFiles[0];
                        }

                        if (!empty($envFiles)) {
                            echo '<span class="error-handler__strong">Environment Files:</span> ' . count($envFiles) . ' file(s) found';
                            echo '<div style="margin-top: 5px;">';
                            foreach ($envFiles as $file) {
                                $isActive = ($activeEnvFile !== '' && realpath($file) === realpath($activeEnvFile));
                                echo '<div style="margin-left: 10px;">- ' . htmlspecialchars(basename($file))
                                    . ($isActive ? ' <span class="error-handler__strong">(active)</span>' : '') . '</div>';
                            }
                            echo '</div>';
                        } else {
                            echo '<span class="error-handler__strong">Environment Files:</span> <span class="eh-warning">No .env files found</span>';
                        }

                        echo '</div>
                                </div>';

                        // Show redacted content of the ACTIVE .env only (the "right" one).
                        if ($activeEnvFile !== '' && file_exists($activeEnvFile) && is_readable($activeEnvFile)) {
                            echo '<div style="margin-bottom: 15px;">
                                    <div style="padding: 5px 10px; background-color: #2d2d2d; color: #569CD6; font-weight: bold; border-radius: 3px 3px 0 0;">
                                        ' . htmlspecialchars(basename($activeEnvFile)) . ' (active)
                                    </div>
                                    <pre style="margin: 0; max-height: 300px; overflow: auto; background-color: #1e1e1e; color: #d4d4d4; padding: 10px; border-radius: 0 0 3px 3px;">';

                            $redactedContent = self::getRedactedEnvContent($activeEnvFile);
                            $lines = explode("\n", $redactedContent);

                            foreach ($lines as $line) {
                                $line = htmlspecialchars($line);

                                if (strpos(trim($line), '#') === 0 || strpos(trim($line), '//') === 0) {
                                    echo '<span style="color: #6A9955;">' . $line . '</span>';
                                } elseif (strpos($line, '=') !== false) {
                                    list($key, $value) = explode('=', $line, 2);
                                    echo '<span class="eh-ini-directive">' . $key . '</span>=<span style="color: ' .
                                        (strpos($value, '*****') !== false ? '#FF7B72' : '#CE9178') .
                                        ';">' . $value . '</span>';
                                } else {
                                    echo $line;
                                }

                                echo "\n";
                            }

                            echo '</pre>
                                  </div>';

                            echo '<div class="eh-info-box-border">
                                    <span style="color:var(--blue);"><span class="error-handler__strong">Note:</span> Sensitive information (passwords, tokens, etc.) has been automatically redacted.</span>
                                  </div>';
                        } else {
                            echo '<pre style="margin: 0; max-height: 400px; overflow: auto; background-color: #1e1e1e; color: #d4d4d4; padding: 10px;">
                                    <div class="eh-warning">No .env files found or files are not readable.</div>
                                  </pre>';
                        }
                    }
    }

    /** Tabblad databaseverbindingen: elke verbinding uit databases.json wordt getest. */
    protected static function renderDebugDbTestTab(): void
    {
                    echo '</div>
                            
                            <!-- Database Tests Tab -->
                            <div class="tab-content eh-tab-content-visible active" id="db-test-tab">
                                <div style="padding: 10px; background-color: #f5f5f5; border-radius: 4px 4px 0 0;">
                                    <span class="error-handler__strong">Database Connection Tests</span>
                                </div>
                                <div style="padding: 15px;">';
                    
                    // The connections as the runtime actually resolved them:
                    // Database::getConfiguredDsn() returns the DSN Bootstrap
                    // registered from databases.json (per-site data/ first, the
                    // platform default second) and falls back to the legacy
                    // conn_<name> Application global per connection. Reading the
                    // globals directly - as this tab used to - tests a different
                    // connection than the one that just failed on any site that
                    // configures its databases in databases.json.
                    $dbConnections = [];
                    if (class_exists('\\App\\Library\\Database')) {
                        // Which logical connections databases.json actually fills -
                        // an entry with an empty connectionString defines nothing and
                        // leaves the legacy global in charge, which is exactly the
                        // case that makes people think the file isn't read at all.
                        $fromJson = [];
                        if (class_exists('\\App\\Library\\Bootstrap')) {
                            $aliases = [
                                'users' => 'users', 'cmausers' => 'users',
                                'data' => 'data', 'database' => 'data', 'main' => 'data',
                                'rep' => 'rep', 'repository' => 'rep',
                            ];
                            try {
                                foreach (\App\Library\Bootstrap::loadDatabasesConfig() as $entry) {
                                    $key = $aliases[strtolower(trim((string)($entry['name'] ?? '')))] ?? null;
                                    if ($key !== null && trim((string)($entry['connectionString'] ?? '')) !== '') {
                                        $fromJson[$key] = true;
                                    }
                                }
                            } catch (\Throwable $e) {
                                // Bootstrap not initialised - fall back to "unknown source"
                            }
                        }

                        foreach (['data', 'rep', 'users'] as $logical) {
                            try {
                                $dsn = \App\Library\Database::getConfiguredDsn($logical);
                            } catch (\Throwable $e) {
                                continue;
                            }
                            if ($dsn === '') {
                                continue; // not configured (rep legitimately falls back to data)
                            }
                            $scheme = strtolower((string)strstr($dsn, ':', true));
                            $dbConnections[] = [
                                'name' => $logical,
                                'source' => isset($fromJson[$logical])
                                    ? 'databases.json'
                                    : 'conn_' . $logical . ' (app.php)',
                                'driver' => $scheme !== '' ? $scheme : 'unknown',
                                'connection_string' => $dsn,
                                'username' => '',
                                'password' => ''
                            ];
                        }
                    }

                    // Fallback for sites without the Database class loaded: the
                    // legacy $GLOBALS['Application'] connection strings.
                    if (empty($dbConnections)) {
                        try {
                            if (isset($GLOBALS['Application']) && is_array($GLOBALS['Application'])) {
                                foreach (['conn_data', 'conn_rep', 'conn_users'] as $legacyKey) {
                                    if (empty($GLOBALS['Application'][$legacyKey])) {
                                        continue;
                                    }
                                    $legacyDsn = (string)$GLOBALS['Application'][$legacyKey];
                                    $scheme = strtolower((string)strstr($legacyDsn, ':', true));
                                    $dbConnections[] = [
                                        'name' => $legacyKey . ' (Legacy)',
                                        'driver' => $scheme !== '' ? $scheme : 'access',
                                        'connection_string' => $legacyDsn,
                                        'username' => '',
                                        'password' => ''
                                    ];
                                }
                            }
                        } catch (\Throwable $e) {
                            // Silently ignore if $GLOBALS['Application'] is not accessible
                        }
                    }

                    if (!empty($dbConnections)) {
                        // Which databases.json the runtime actually loaded (set by
                        // Bootstrap::loadDatabasesConfig): data/databases.json when the
                        // site has one, otherwise the platform default in cma/config.
                        echo '<div class="eh-conn-source">Config: '
                             . htmlspecialchars((string)($GLOBALS['_db_config_source'] ?? 'no databases.json loaded'))
                             . '</div>';
                        echo '<table class="request-data">
                                <tr>
                                    <th>Connection Name</th>
                                    <th>Driver</th>
                                    <th>Status</th>
                                    <th>Details</th>
                                </tr>';
                        
                        foreach ($dbConnections as $connection) {
                            if (!isset($connection['name']) || !isset($connection['driver'])) {
                                continue;
                            }
                            
                            $name = $connection['name'];
                            $driver = $connection['driver'];
                            $status = 'Not Tested';
                            $details = '';
                            
                            // Every entry carries a full PDO DSN, so it is opened
                            // exactly as the runtime would open it.
                            $dsn = (string)($connection['connection_string'] ?? '');

                            // A file-based DSN (Access/SQLite) that points at a
                            // missing file fails inside the driver with a message
                            // that rarely mentions the path, so check it up front.
                            $missingFile = '';
                            if (preg_match('/(?:Dbq|Database)=([^;]+)/i', $dsn, $m) || preg_match('/^sqlite:(.+)$/i', $dsn, $m)) {
                                $file = trim($m[1]);
                                if ($file !== '' && strcasecmp($file, ':memory:') !== 0 && !is_file($file)) {
                                    $missingFile = $file;
                                }
                            }
                            try {
                                $status = $dsn !== ''
                                    ? self::testDatabaseConnection(
                                        $dsn,
                                        $connection['username'] ?? '',
                                        $connection['password'] ?? ''
                                      )
                                    : ['success' => false, 'message' => 'No connection string configured'];
                            } catch (\Throwable $e) {
                                $status = ['success' => false, 'message' => 'Error testing connection: ' . $e->getMessage()];
                            }

                            $statusClass = ($status['success'] ?? false) ? 'green' : 'red';
                            $statusText = ($status['success'] ?? false) ? 'Connected' : 'Failed';
                            $details = $status['message'] ?? '';
                            if ($missingFile !== '') {
                                $details = 'File does not exist: ' . $missingFile . ' — ' . $details;
                            }

                            echo '<tr>
                                    <td><span class="error-handler__strong">' . htmlspecialchars($name) . '</span>'
                                        . (isset($connection['source']) ? ' <span class="eh-conn-source">via ' . htmlspecialchars($connection['source']) . '</span>' : '')
                                        . '<div class="eh-conn-dsn">' . htmlspecialchars($dsn) . '</div></td>
                                    <td>' . htmlspecialchars($driver) . '</td>
                                    <td style="color: ' . $statusClass . ';">' . $statusText . '</td>
                                    <td>' . htmlspecialchars($details) . '</td>
                                  </tr>';
                        }
                        
                        echo '</table>';
                    } else {
                        echo '<div class="alert" style="background-color: #f8d7da; color: #721c24; padding: 10px; border-radius: 4px;">
                                No database connections found in configuration.
                              </div>';
                    }
    }

    /** Tabblad Filesystem: systeemgegevens, schijfruimte en maprechten. */
    protected static function renderDebugFilesystemTab(): void
    {
                    echo '</div>
                            </div>
                            
                            <!-- File System Status Tab -->
                            <div class="tab-content eh-tab-content-hidden" id="filesystem-tab">
                                <div style="padding: 10px; background-color: #f5f5f5; border-radius: 4px 4px 0 0;">
                                    <span class="error-handler__strong">File System Status</span>
                                </div>
                                <div style="padding: 15px;">';
                    
                    // System information first
                    echo '<div style="margin-bottom: 20px;">
                            <h4>System Information</h4>
                            <table class="request-data">
                                <tr>
                                    <th>Item</th>
                                    <th>Value</th>
                                </tr>
                                <tr>
                                    <td>Server OS</td>
                                    <td>' . htmlspecialchars(PHP_OS) . '</td>
                                </tr>
                                <tr>
                                    <td>Current Working Directory</td>
                                    <td>' . htmlspecialchars(getcwd()) . '</td>
                                </tr>';

                    // Only show PHP User on Unix/Linux systems where it's meaningful
                    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
                        $userInfo = @posix_getpwuid(posix_geteuid());
                        if ($userInfo && isset($userInfo['name'])) {
                            echo '<tr>
                                    <td>PHP User</td>
                                    <td>' . htmlspecialchars($userInfo['name']) . '</td>
                                  </tr>';
                        }
                    } elseif (function_exists('get_current_user')) {
                        $currentUser = get_current_user();
                        if ($currentUser && $currentUser !== 'Unknown') {
                            echo '<tr>
                                    <td>PHP Process Owner</td>
                                    <td>' . htmlspecialchars($currentUser) . '</td>
                                  </tr>';
                        }
                    }

                    echo '<tr>
                                    <td>Disk Free Space</td>
                                    <td>' . htmlspecialchars(self::formatFileSize(disk_free_space('.'))) . ' / ' .
                                        htmlspecialchars(self::formatFileSize(disk_total_space('.'))) . '</td>
                                </tr>
                            </table>
                          </div>';
                    
                    // Check important directories. Resolved against the site root
                    // rather than the working directory - under IIS the cwd is the
                    // running script's folder, so './logs' from /cma/main.php would
                    // look for cma/logs. Non-existing entries are skipped below, so
                    // both spellings of the sessions dir can be listed.
                    $fsRoot = (class_exists('\\App\\Library\\Bootstrap') && \App\Library\Bootstrap::getRootDir() !== '')
                        ? rtrim(\App\Library\Bootstrap::getRootDir(), "/\\")
                        : '.';
                    $importantDirs = [
                        $fsRoot => 'Site Root',
                        $fsRoot . '/data' => 'Data Directory (JSON config, Access files)',
                        $fsRoot . '/data/db' => 'Database Directory',
                        $fsRoot . '/db' => 'Database Directory (old location)',
                        $fsRoot . '/.config' => 'Config Directory',
                        $fsRoot . '/.logs' => 'Logs Directory',
                        $fsRoot . '/.cache' => 'Cache Directory',
                        $fsRoot . '/.sessions' => 'Sessions Directory',
                        $fsRoot . '/uploads' => 'Uploads Directory',
                        $fsRoot . '/vendor' => 'Vendor Directory'
                    ];
                    
                    echo '<div>
                            <h4>Directory Permissions</h4>
                            <table class="request-data">
                                <tr>
                                    <th>Directory</th>
                                    <th>Read</th>
                                    <th>Write</th>
                                    <th>Execute</th>
                                    <th>Permissions</th>
                                </tr>';

                    foreach ($importantDirs as $dir => $label) {
                        $path = realpath($dir);
                        $exists = $path && is_dir($path);

                        // Show expected-but-missing directories instead of hiding
                        // them, so a removed or relocated dir is visible in the audit
                        // rather than silently absent.
                        if (!$exists) {
                            echo '<tr>
                                    <td><span class="error-handler__strong">' . htmlspecialchars($label) . '</span><br><small>' . htmlspecialchars($dir) . '</small></td>
                                    <td colspan="4"><span style="color: red;">✗ missing</span></td>
                                  </tr>';
                            continue;
                        }

                        $readable = is_readable($path);
                        $writable = is_writable($path);
                        $executable = is_executable($path);
                        $perms = substr(sprintf('%o', fileperms($path)), -4);

                        echo '<tr>
                                <td><span class="error-handler__strong">' . htmlspecialchars($label) . '</span><br><small>' . htmlspecialchars($path) . '</small></td>
                                <td>' . self::renderPermissionStatus($readable) . '</td>
                                <td>' . self::renderPermissionStatus($writable) . '</td>
                                <td>' . self::renderPermissionStatus($executable) . '</td>
                                <td>' . $perms . '</td>
                              </tr>';
                    }

                    echo '</table>
                          </div>';
                    
                    echo '</div>
                            </div>
                        </div>';
    }

    /** Tabblad Logs (alleen in development): de laatste regels van het errorlog. */
    protected static function renderDebugLogsTab(): void
    {
                    // Add logs tab content if in development mode
                    if (self::$config['environment'] === 'development' && 
                        self::$config['error_log_file'] && 
                        file_exists(self::$config['error_log_file'])) {
                        
                        $logEntries = self::getRecentLogEntries(self::$config['error_log_file'], 100);
                        
                        if (!empty($logEntries)) {
                            echo '<div class="tab-content eh-tab-content-hidden" id="logs-tab">
                                    <div class="eh-section-header">
                                        <div>
                                            <span class="error-handler__strong">Log File:</span> ' . htmlspecialchars(self::$config['error_log_file']) . '
                                            <span class="eh-phpinfo-header-item"><span class="error-handler__strong">Size:</span> ' . 
                                            htmlspecialchars(self::formatFileSize(filesize(self::$config['error_log_file']))) . '</span>
                                        </div>
                                        <div class="button-group">
                                        </div>
                                    </div>
                                    <pre id="log-entries" style="margin: 0; max-height: 400px; overflow: auto; background-color: #1e1e1e; color: #d4d4d4; padding: 10px;">';
                                    
                            foreach ($logEntries as $entry) {
                                // Color code the log entries based on their content
                                $line = htmlspecialchars($entry);
                                
                                // Apply styling to ERROR, WARNING, NOTICE, etc.
                                $coloredLine = preg_replace(
                                    '/\[(ERROR|FATAL|CRITICAL|ALERT|EMERGENCY)\]/i',
                                    '<span style="color: #ff5f5f; font-weight: bold;">[$1]</span>',
                                    $line
                                );
                                $coloredLine = preg_replace(
                                    '/\[(WARNING|WARN)\]/i',
                                    '<span style="color: #ffdf5f; font-weight: bold;">[$1]</span>',
                                    $coloredLine
                                );
                                $coloredLine = preg_replace(
                                    '/\[(INFO|NOTICE)\]/i',
                                    '<span style="color: #5fa9ff; font-weight: bold;">[$1]</span>',
                                    $coloredLine
                                );
                                $coloredLine = preg_replace(
                                    '/\[(DEBUG)\]/i',
                                    '<span style="color: #5fdfa7; font-weight: bold;">[$1]</span>',
                                    $coloredLine
                                );
                                
                                // Color timestamps
                                $coloredLine = preg_replace(
                                    '/(\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[\+-]\d{2}:\d{2})?\])/i',
                                    '<span style="color: #5fa9ff;">$1</span>',
                                    $coloredLine
                                );
                                
                                // Color stack traces
                                $coloredLine = preg_replace(
                                    '/(Stack trace:|#\d+)/i',
                                    '<span style="color: #ffdf5f; font-weight: bold;">$1</span>',
                                    $coloredLine
                                );
                                
                                echo $coloredLine . "\n";
                            }
                            
                            echo '</pre>
                                </div>';
                        }
                    }
                    
                echo '</div>
                </div>';
    }

    /** De vorige exception (als die er is) en de afsluiting van de pagina met de kopieerhulp. */
    protected static function renderErrorPreviousAndFooter(\Throwable $exception): void
    {
        // Show previous exception if any
        $previous = $exception->getPrevious();
        if ($previous) {
            echo '<div class="card">
                    <div class="card-header">Previous Exception</div>
                    <div class="card-body">
                        <div class="error-details">
                            <span class="error-handler__strong">' . get_class($previous) . ':</span> ' . htmlspecialchars($previous->getMessage()) . '
                            <div class="file-path">
                                in ' . htmlspecialchars($previous->getFile()) . ' on line ' . $previous->getLine() . '
                            </div>
                        </div>
                    </div>
                </div>';
        }

        echo '</div>
        <script>
            // Copy helper that also works on insecure (http) origins where
            // navigator.clipboard is undefined — falls back to execCommand. Returns
            // a Promise so the copy buttons keep their .then() feedback.
            function cmaCopyToClipboard(text) {
                text = (text === null || text === undefined) ? "" : String(text);
                if (window.navigator && navigator.clipboard && navigator.clipboard.writeText) {
                    return navigator.clipboard.writeText(text);
                }
                return new Promise(function(resolve, reject) {
                    try {
                        var ta = document.createElement("textarea");
                        ta.value = text; ta.setAttribute("readonly", "");
                        ta.style.position = "fixed"; ta.style.top = "-9999px";
                        document.body.appendChild(ta); ta.select();
                        var ok = document.execCommand("copy");
                        document.body.removeChild(ta);
                        ok ? resolve() : reject(new Error("copy failed"));
                    } catch (e) { reject(e); }
                });
            }

            function showTab(tabName) {
                var selectedTab = document.getElementById(tabName + "-tab");
                if (!selectedTab) { return false; }

                // This page has MORE THAN ONE tab group (Debug information +
                // Diagnostics & Tests). Scope every hide/show to the group (card)
                // that owns the selected tab — a page-global toggle would blank
                // the other group active tab.
                var group = selectedTab.closest(".card") || document;

                var tabContents = group.getElementsByClassName("tab-content");
                for (var i = 0; i < tabContents.length; i++) {
                    tabContents[i].style.display = "none";
                    tabContents[i].classList.remove("active");
                }

                var tabButtons = group.getElementsByClassName("tab-button");
                for (var i = 0; i < tabButtons.length; i++) {
                    tabButtons[i].classList.remove("active");
                }

                selectedTab.style.display = "block";
                selectedTab.classList.add("active");

                for (var i = 0; i < tabButtons.length; i++) {
                    if (tabButtons[i].getAttribute("data-tab") === tabName) {
                        tabButtons[i].classList.add("active");
                    }
                }

                return false;
            }

            // Re-assert the initially-active tab of each group from JS. That tab
            // visibility otherwise depends on the async errorhandler.css
            // (.eh-tab-content-visible/-hidden); if that stylesheet lands after
            // first paint the wrong tab can flash. Running showTab() per group
            // pins the intended tab via inline styles, independent of the CSS.
            function initErrorTabs() {
                var groups = document.getElementsByClassName("tab-buttons");
                for (var g = 0; g < groups.length; g++) {
                    var active = groups[g].querySelector(".tab-button.active") ||
                                 groups[g].querySelector(".tab-button");
                    if (active) { showTab(active.getAttribute("data-tab")); }
                }
            }
            
            // Toggle comments visibility in php.ini display
            function toggleComments() {
                var checkbox = document.getElementById("hideCommentsCheckbox");
                var comments = document.getElementsByClassName("ini-comment");

                for (var i = 0; i < comments.length; i++) {
                    if (checkbox.checked) {
                        comments[i].classList.add("hidden");
                    } else {
                        comments[i].classList.remove("hidden");
                    }
                }
            }

            // Apply initial state (comments hidden by default) and pin the active
            // tab of each group.
            document.addEventListener("DOMContentLoaded", function() {
                toggleComments();
                initErrorTabs();
            });
            // Safety net for the async-stylesheet race: re-assert once things settle.
            setTimeout(initErrorTabs, 300);

            // Simple function to ask Claude for help
            function askClaudeHelp() {
                var errorType = document.querySelector("header h1").innerText || "Unknown Error";
                var errorMessage = document.querySelector(".exception-message").innerText || "No message available";
                var errorLocation = document.querySelector(".exception-type").innerText || "Unknown location";
                var sourceCode = document.querySelector(".code-content").innerHTML || "No code available";
                
                var prompt = "I need help debugging the following PHP error:\\n\\n";
                prompt += "Error Type: " + errorType + "\\n";
                prompt += "Error Message: " + errorMessage + "\\n";
                prompt += "Location: " + errorLocation + "\\n\\n";
                prompt += "Code Context:\\n```php\\n" + sourceCode + "\\n```\\n\\n";
                prompt += "Please explain what is causing this error and how to fix it. Thank you!";
                
                window.open("https://claude.ai/new?q=" + encodeURIComponent(prompt), "_blank");
                return false;
            }
        </script>
    </body>
</html>';
    }

    /**
     * Get formatted trace frames from an exception
     *
     * @param \Throwable $exception The exception
     * @return array Formatted stack trace frames
     */
    protected static function getTraceFrames(\Throwable $exception): array
    {
        $trace = $exception->getTrace();

        // Add the exception's file and line as the first frame
        array_unshift($trace, [
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);

        return $trace;
    }

    /**
     * Get lines of code from a file
     *
     * @param string $file File path
     * @param int $lineNumber Line number to focus on
     * @param int $context Number of lines before and after the focus line
     * @return array Array of lines
     */
    protected static function getFileLines(string $file, int $lineNumber, int $context = 5): array
    {
        $lines = [];

        if (file_exists($file) && is_readable($file)) {
            $fileContent = file($file);
            $start = max(0, $lineNumber - $context - 1);
            $end = min(count($fileContent), $lineNumber + $context);

            for ($i = $start; $i < $end; $i++) {
                $lines[$i + 1] = isset($fileContent[$i]) ? $fileContent[$i] : '';
            }
        }

        return $lines;
    }

    /**
     * Een foutantwoord mag de browser nooit bewaren. Een scherm kan zijn cacheheaders al gezet hebben voordat het misging: form.php
     * zet ETag en "public, max-age" vóór het sjabloon gemaakt wordt. Dan bewaarde de browser de foutpagina een dag als het formulier,
     * en kreeg hij daarna op zijn ETag steeds 304, ook toen de fout op de server allang weg was (een herstart hielp niet).
     */
    public static function geenBrowsercache(): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('ETag');
        header_remove('Last-Modified');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
    }

    /**
     * Set HTTP response code safely
     * 
     * @param int $statusCode The HTTP status code to set
     * @return bool Whether the status code was successfully set
     */
    protected static function setHttpResponseCode(int $statusCode): bool
    {
        // Check if headers have already been sent
        if (headers_sent($file, $line)) {
            // Log the issue but don't try to set the status code
            if (self::$config['log_errors']) {
                error_log("Warning: Could not set HTTP status code to {$statusCode} - headers already sent in {$file} on line {$line}");
            }
            return false;
        }
        
        // Set the status code
        http_response_code($statusCode);
        return true;
    }
    
    /**
     * Format a file size in bytes to a human-readable format
     * 
     * @param int $bytes File size in bytes
     * @param int $precision Number of decimal places to include
     * @return string Formatted file size with units
     */
    protected static function formatFileSize(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        
        $bytes /= pow(1024, $pow);
        
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
    
    /**
     * Get redacted content of the .env file
     * Automatically masks sensitive information like passwords and keys
     * 
     * @param string $envFilePath Path to the .env file
     * @return string Redacted content of the .env file
     */
    protected static function getRedactedEnvContent(string $envFilePath): string
    {
        if (!file_exists($envFilePath) || !is_readable($envFilePath)) {
            return "Unable to read .env file";
        }
        
        $content = file_get_contents($envFilePath);
        $lines = explode("\n", $content);
        $redactedLines = [];
        
        // Sensitive KEY-name patterns — deliberately broad, because failing to
        // redact leaks a secret while over-redacting only hides a value. Note
        // '/pass/i' catches SMTP_PASS/passwd/passphrase, '/key/i' catches
        // API_KEY/PRIVATE_KEY, '/conn|dsn/i' catch connection strings.
        $sensitivePatterns = [
            '/pass/i', '/pwd/i', '/secret/i', '/key/i', '/token/i',
            '/auth/i', '/credential/i', '/apikey/i', '/client_id/i',
            '/client_secret/i', '/username/i', '/salt/i', '/hash/i',
            '/signature/i', '/private/i', '/cert/i', '/dsn/i', '/conn/i',
            '/webhook/i', '/bearer/i', '/session/i', '/passphrase/i',
        ];

        foreach ($lines as $line) {
            // Skip empty lines and comments
            if (empty(trim($line)) || strpos(trim($line), '#') === 0) {
                $redactedLines[] = $line;
                continue;
            }

            // Check if the line contains a key-value pair
            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Check if the key contains any sensitive patterns
                $isSensitive = false;
                foreach ($sensitivePatterns as $pattern) {
                    if (preg_match($pattern, $key)) {
                        $isSensitive = true;
                        break;
                    }
                }

                if ($isSensitive && $value !== '') {
                    // Keep first character if longer than 3 chars, else fully mask.
                    $value = (strlen($value) > 3) ? (substr($value, 0, 1) . '*****') : '*****';
                } else {
                    // Even a "non-sensitive" key can carry embedded credentials in
                    // its value (DSN/URL/ODBC connection strings) — scrub those too.
                    $value = self::scrubEmbeddedSecrets($value);
                }
                $redactedLines[] = $key . '=' . $value;
            } else {
                $redactedLines[] = $line;
            }
        }

        return implode("\n", $redactedLines);
    }

    /**
     * Mask credentials embedded inside a value even when the KEY name gave no
     * hint — the classic leak being a connection string / URL whose key is just
     * "DATABASE_URL" or "conn". Two shapes are covered: userinfo in a URL
     * (scheme://user:PASS@host) and inline secret assignments in an ODBC/PDO DSN
     * (…;Pwd=PASS;…). Never throws; returns the value unchanged if nothing matches.
     *
     * @param string $value
     * @return string
     */
    protected static function scrubEmbeddedSecrets(string $value): string
    {
        // scheme://user:password@host  ->  scheme://user:*****@host
        $value = preg_replace('#(://[^:/@\s]+:)[^@/\s]+(@)#', '$1*****$2', $value) ?? $value;
        // Inline secret assignments inside a connection string / DSN, e.g.
        // "Driver={…};Uid=x;Pwd=secret;" or "password=secret".
        $value = preg_replace(
            '/((?:pwd|passwd|password|pass|secret|token|api[_-]?key|key|auth)\s*=\s*)[^;\s"\']+/i',
            '${1}*****',
            $value
        ) ?? $value;
        return $value;
    }
    
    /**
     * Test a database connection without exposing credentials
     * 
     * @param string $dsn DSN connection string
     * @param string $username Database username
     * @param string $password Database password
     * @return array Result with success status and message
     */
    protected static function testDatabaseConnection(string $dsn, string $username, string $password): array
    {
        // Safety measure: truncate any overly long DSN for displaying in errors
        $displayDsn = strlen($dsn) > 50 ? substr($dsn, 0, 47) . '...' : $dsn;
        // Mask credentials from the displayed DSN
        $displayDsn = preg_replace('/password=[^;]*/i', 'password=*****', $displayDsn);
        
        try {
            // Set a short timeout for connection
            $options = [
                \PDO::ATTR_TIMEOUT => 5, // 5 seconds timeout
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION
            ];
            
            // Check if PDO class exists
            if (!class_exists('\\PDO')) {
                return [
                    'success' => false,
                    'message' => 'PDO extension not available'
                ];
            }
            
            // Attempt connection
            $pdo = new \PDO($dsn, $username, $password, $options);
            
            // If we get here, the connection succeeded
            return [
                'success' => true,
                'message' => 'Successfully connected'
            ];
        } catch (\PDOException $e) {
            // Strip credentials from error message
            $errorMessage = $e->getMessage();
            $errorMessage = preg_replace('/password=[^;]*/i', 'password=*****', $errorMessage);
            
            return [
                'success' => false,
                'message' => 'Connection failed: ' . $errorMessage
            ];
        } catch (\Exception $e) {
            // Handle any other exceptions
            return [
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Render a visual indicator for permission status
     * 
     * @param bool $status Permission status
     * @return string HTML for the status indicator
     */
    protected static function renderPermissionStatus(bool $status): string
    {
        if ($status) {
            return '<span style="color: green;">✓</span>';
        } else {
            return '<span style="color: red;">✗</span>';
        }
    }
    
    /**
     * Get the most recent log entries from a log file
     * 
     * @param string $logFile Path to the log file
     * @param int $numLines Number of lines to retrieve
     * @return array An array of log entries, most recent first
     */
    protected static function getRecentLogEntries(string $logFile, int $numLines = 100): array
    {
        // If log file doesn't exist or isn't readable, return empty array
        if (!file_exists($logFile) || !is_readable($logFile)) {
            return [];
        }
        
        // Use efficient approach to read the last N lines without loading the whole file
        $lines = [];
        $fp = fopen($logFile, 'r');
        
        // Get the file size
        fseek($fp, 0, SEEK_END);
        $fileSize = ftell($fp);
        
        // No lines if the file is empty
        if ($fileSize === 0) {
            fclose($fp);
            return [];
        }
        
        // Average line length - adjust based on your log format
        $avgLineLength = 300; 
        
        // Calculate the approximate position to start reading
        // Read extra lines to ensure we get at least the number requested
        $seekPosition = max(0, $fileSize - ($numLines * $avgLineLength * 2));
        
        // Seek to the position
        fseek($fp, $seekPosition);
        
        // If we're not at the beginning of the file, discard the first line
        // because it's likely to be a partial line
        if ($seekPosition > 0) {
            fgets($fp);
        }
        
        // Read all remaining lines
        $allLines = [];
        while (!feof($fp)) {
            $line = fgets($fp);
            if ($line !== false && !empty(trim($line))) {
                $allLines[] = rtrim($line);
            }
        }
        
        fclose($fp);
        
        // Take only the requested number of lines, most recent first
        $lines = array_slice(array_reverse($allLines), 0, $numLines);

        return $lines;
    }

    /**
     * Handle bootstrap errors with user-friendly messaging (Change #414)
     *
     * Called from _bootstrap.php when critical initialization fails
     * Provides clear error messages for common bootstrap issues
     *
     * @param string $message Error message
     * @param string $errorCode Error code for identification
     * @return void
     */
    public static function handleBootstrapError(string $message, string $errorCode): void
    {
        // Detect if we're in debug mode
        $debug = false;
        if (isset($GLOBALS['Application']['omgeving'])) {
            $env = strtoupper($GLOBALS['Application']['omgeving']);
            $debug = in_array($env, ['L', 'O', 'T']); // Local, Development, Test
        }

        // Build user-friendly error page
        $title = 'Application Bootstrap Error';
        $heading = 'Configuration Error';

        // Map error codes to user-friendly descriptions
        $descriptions = [
            'BOOTSTRAP_SESSION_DIR_CREATE' => [
                'title' => 'Session Directory Creation Failed',
                'description' => 'The application could not create a directory to store session data.',
                'solution' => 'Ensure the web server has write permissions to the application directory.'
            ],
            'BOOTSTRAP_SESSION_DIR_PERMS' => [
                'title' => 'Session Directory Not Writable',
                'description' => 'The session directory exists but the web server cannot write to it.',
                'solution' => 'Run: <code>chmod 755 sessions/</code> (or 777 if needed) in the application root directory.'
            ],
            'BOOTSTRAP_SESSION_START' => [
                'title' => 'Session Start Failed',
                'description' => 'The application could not initialize the session system.',
                'solution' => 'Check PHP session configuration and server permissions.'
            ]
        ];

        $errorInfo = $descriptions[$errorCode] ?? [
            'title' => 'Bootstrap Error',
            'description' => 'An error occurred during application initialization.',
            'solution' => 'Contact system administrator.'
        ];

        // HTML output with styling
        echo '<!DOCTYPE html>';
        echo '<html lang="en">';
        echo '<head>';
        echo '<meta charset="UTF-8">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1.0">';
        echo '<title>' . htmlspecialchars($title) . '</title>';
        echo '<style>';
        echo 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; padding: 0; background: #f5f5f5; }';
        echo '.error-container { max-width: 800px; margin: 40px auto; background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }';
        echo '.error-header { background: #dc3545; color: white; padding: 20px 30px; border-radius: 8px 8px 0 0; }';
        echo '.error-header h1 { margin: 0; font-size: 24px; }';
        echo '.error-body { padding: 30px; }';
        echo '.error-title { color: #dc3545; font-size: 20px; margin-bottom: 15px; }';
        echo '.error-message { background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin-bottom: 20px; }';
        echo '.error-solution { background: #d1ecf1; border-left: 4px solid #0c5460; padding: 15px; margin-bottom: 20px; }';
        echo '.error-solution strong { color: #0c5460; }';
        echo '.technical-details { background: #f8f9fa; border: 1px solid #dee2e6; padding: 15px; border-radius: 4px; font-family: monospace; font-size: 13px; }';
        echo '.code { background: #e9ecef; padding: 2px 6px; border-radius: 3px; font-family: monospace; }';
        echo '</style>
    <link rel="stylesheet" href="/library/assets/css/errorhandler.css">
';
        echo '</head>';
        echo '<body>';
        echo self::maintenanceNoticeHtml();
        echo '<div class="error-container">';
        echo '<div class="error-header" style="display:flex;justify-content:space-between;align-items:center">';
        echo '<h1 style="margin:0">⚠️ ' . htmlspecialchars($errorInfo['title']) . '</h1>';
        echo '<button onclick="var t=document.querySelector(\'.error-message\').textContent+\'\\n\'+document.querySelector(\'.error-solution\').textContent;cmaCopyToClipboard(t).then(function(){this.textContent=\'Gekopieerd!\';setTimeout(function(){this.innerHTML=\'&#128203; Kopieer\'}.bind(this),2000)}.bind(this))" style="background:#fff3;color:white;border:1px solid #fff6;border-radius:4px;padding:5px 10px;cursor:pointer;font-size:12px" title="Kopieer foutmelding">&#128203; Kopieer</button>';
        echo '</div>';
        echo '<div class="error-body">';
        echo '<div class="error-message">';
        echo '<span class="error-handler__strong">What happened:</span><br>';
        echo htmlspecialchars($errorInfo['description']);
        echo '</div>';
        echo '<div class="error-solution">';
        echo '<span class="error-handler__strong">How to fix:</span><br>';
        echo $errorInfo['solution']; // Allow HTML for <code> tags
        echo '</div>';

        if ($debug) {
            echo '<div class="technical-details">';
            echo '<span class="error-handler__strong">Technical Details (Debug Mode):</span><br>';
            echo 'Error Code: ' . htmlspecialchars($errorCode) . '<br>';
            echo 'Message: ' . htmlspecialchars($message) . '<br>';
            echo 'PHP Version: ' . PHP_VERSION . '<br>';
            echo 'Server: ' . ($_SERVER['SERVER_SOFTWARE'] ?? 'Unknown') . '<br>';
            echo 'Document Root: ' . ($_SERVER['DOCUMENT_ROOT'] ?? 'Unknown') . '<br>';
            echo '</div>';
        }

        echo '</div>';
        echo '</div>';
        echo '</body>';
        echo '</html>';

        // Log the error
        error_log("Bootstrap Error [$errorCode]: $message");

        // Exit to prevent further execution
        exit(1);
    }
}