<?php
/**
 * Database Backup & Restore Tool
 *
 * Combined tool for backup creation, restoration, and management.
 * - SQLite and MS Access: Copies the database file
 * - MySQL, PostgreSQL, SQL Server: Creates/restores SQL dumps
 *
 * Backup files are stored in /backup with timestamp: yyyy-mm-dd-hh-mm_dbname_backup.*
 * Backup metadata (descriptions) are stored in /backup/backups.json
 */

use App\Library\Bootstrap;
use App\Library\Database;
use App\Library\DatabaseRelease;
use App\Library\Request;
use App\Library\Response;
use App\Library\Server;
use Cma\SecurityHelper;
use Cma\Services\BackupService;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';
// Een tool-pagina met de lichte JS-bundel (zie cma_js_bundle_light() in bootstrap.inc)
define('CMA_JS_PROFILE', 'light');

// Check access - admin or developer only
if (!SecurityHelper::isAdmin()) {
    echo '<lib-message type="error">Geen toegang - alleen beheerders</lib-message>';
    exit;
}

Response::noCache();

// Get site root and backup directory
$siteRoot = dirname(__DIR__, 2);
// data/.backup — zie BackupService::bepaalBackupDir(): die kiest de nieuwe plek, en valt
// alleen terug op de oude .backup in de siteroot zolang migratie 9.23.0 nog niet is gedraaid
// en daar nog kopieën staan. Eén bepaler voor de tool en de service, anders kijken ze straks
// in verschillende mappen.
$backupDir = BackupService::bepaalBackupDir($siteRoot);
$dbDir = $siteRoot . '/db';

// Ensure backup directory exists
if (!is_dir($backupDir)) {
    if (!@mkdir($backupDir, 0755, true)) {
        echo '<lib-message type="error">Kan backup map niet aanmaken: ' . htmlspecialchars($backupDir) . '</lib-message>';
        exit;
    }
}

// Load databases configuration from the same place as the live runtime
// (data/databases.json, via Bootstrap) so the backup tool sees the exact
// databases the app connects to.
$databases = Bootstrap::loadDatabasesConfig();

// databases.json is only the first of three layers the runtime resolves in
// Bootstrap::initDatabaseConnections(): it also honours the legacy conn_*
// Application globals and the default Access files (db/main.mdb, db/CMAUsers.mdb).
// A site that connects through those without a matching databases.json entry
// would otherwise show "Geen databases gevonden" even though the app clearly
// has a working 'data' connection. Append any configured logical connection
// (data/users/rep) that the JSON didn't already list, using the same resolved
// DSN the live connections use, so the backup list matches what the app uses.
$seenDbNames = [];
foreach ($databases as $db) {
    $seenDbNames[strtolower(trim((string)($db['name'] ?? '')))] = true;
}
foreach (['data', 'users', 'rep'] as $logical) {
    if (!isset($seenDbNames[$logical]) && Database::isConfigured($logical)) {
        $databases[] = ['name' => $logical, 'type' => 'access'];
    }
}

// Build database list for backup
$foundDatabases = [];
foreach ($databases as $db) {
    // Een externe, alleen-lezen database (readonly in databases.json) is van een ander systeem: geen back-up of vrijgeven
    if (!empty($db['readonly'])) {
        continue;
    }
    $type = strtolower($db['type'] ?? BackupService::detectDatabaseType($db));
    $connString = $db['connectionString'] ?? '';
    $name = $db['name'] ?? $db['title'] ?? 'unknown';

    // If connectionString is empty, fall back to the DSN registered from
    // databases.json by Bootstrap (with a legacy conn_* fallback inside).
    if (empty($connString)) {
        $connString = Database::getConfiguredDsn($name);
    }

    $filePath = '';
    if (!empty($db['path'])) {
        $filePath = $db['path'];
        if (str_starts_with($filePath, '/')) {
            $filePath = $siteRoot . $filePath;
        } elseif (!file_exists($filePath)) {
            $filePath = $siteRoot . '/' . $filePath;
        }
    } elseif (preg_match('/Data Source=\[([^\]]+)\]/', $connString, $matches)) {
        $filePath = str_replace(['[', ']'], '', $matches[1]);
        $filePath = $siteRoot . '/' . ltrim($filePath, '/');
    } elseif (preg_match('/Data Source=([^;]+)/', $connString, $matches)) {
        $filePath = trim($matches[1]);
        if (!file_exists($filePath)) {
            $filePath = $siteRoot . '/' . ltrim($filePath, '/');
        }
    } elseif (preg_match('/Dbq=([^;]+)/i', $connString, $matches)) {
        // Access ODBC driver uses Dbq= instead of Data Source=
        $filePath = trim($matches[1]);
        if (!file_exists($filePath)) {
            $filePath = $siteRoot . '/' . ltrim($filePath, '/');
        }
    }

    $foundDatabases[] = [
        'name' => $name,
        'title' => $db['title'] ?? $name,
        'type' => $type,
        'path' => $filePath,
        'connectionString' => $connString
    ];
}

// Build a map of database names to their paths for restore
$dbPathMap = [];
foreach ($databases as $db) {
    $connString = $db['connectionString'] ?? '';
    $name = strtolower($db['name'] ?? '');

    // If connectionString is empty, fall back to the DSN registered from
    // databases.json by Bootstrap (with a legacy conn_* fallback inside).
    if (empty($connString)) {
        $connString = Database::getConfiguredDsn($name);
    }

    if (!empty($db['path'])) {
        $filePath = $db['path'];
        if (str_starts_with($filePath, '/')) {
            $dbPathMap[$name] = $siteRoot . $filePath;
        } else {
            $dbPathMap[$name] = $siteRoot . '/' . $filePath;
        }
    } elseif (preg_match('/Data Source=\[([^\]]+)\]/', $connString, $matches)) {
        $filePath = str_replace(['[', ']'], '', $matches[1]);
        $dbPathMap[$name] = $siteRoot . '/' . ltrim($filePath, '/');
    } elseif (preg_match('/Dbq=([^;]+)/i', $connString, $matches)) {
        // Access ODBC driver uses Dbq= instead of Data Source=
        $filePath = trim($matches[1]);
        if (file_exists($filePath)) {
            $dbPathMap[$name] = $filePath;
        } else {
            $dbPathMap[$name] = $siteRoot . '/' . ltrim($filePath, '/');
        }
    }
}

// Also add common locations for scanned databases
if (is_dir($dbDir)) {
    foreach (glob($dbDir . '/*.{sqlite,db,mdb,accdb}', GLOB_BRACE) as $file) {
        $name = strtolower(pathinfo($file, PATHINFO_FILENAME));
        if (!isset($dbPathMap[$name])) {
            $dbPathMap[$name] = $file;
        }
    }
}

// Initialize BackupService
$backupService = new BackupService($backupDir);

// Determine current tab and action
$tab = Request::query('tab', 'create');
$action = Request::post('action', '') ?: Request::query('action', '');
$selectedFile = Request::query('file', '') ?: Request::post('file', '');
$results = [];
$restoreResult = null;

$maintFlag = $siteRoot . '/maintenance.flag';
$releaseNotice = null;
if ($action === 'release') {
    // De site stilzetten en de Access-databases vrijgeven: vlag aan + app-pool recyclen (zie DatabaseRelease)
    $message = trim((string) Request::post('message', '')) ?: 'Wij voeren onderhoud aan de database uit. De site is zo weer beschikbaar.';
    $r = DatabaseRelease::release($message, Request::post('retry', '1') === '1');
    if (!$r['flag']) {
        $releaseNotice = ['error', 'Kon het vlagbestand niet schrijven: ' . htmlspecialchars($maintFlag) . ' (schrijfrechten?).'];
    } elseif (!$r['recycled']) {
        $releaseNotice = ['warning', 'De site staat in onderhoud, maar de app-pool kon niet worden hersteld (geen <code>web.config</code> of geen schrijfrechten). '
            . 'Herstart de app-pool of php-cgi zelf; pas daarna komen de databases vrij.'];
    } else {
        $releaseNotice = ['success', 'De site staat in onderhoud en de app-pool wordt hersteld. Binnen enkele seconden sluiten de processen hun verbindingen: '
            . 'ververs de lijst hieronder (Opnieuw controleren) tot de database <span class="cma-tool__strong">Vrij</span> is. Daarna kun je kopiëren of comprimeren.'];
    }
} elseif ($action === 'release_off') {
    $releaseNotice = (!is_file($maintFlag) || @unlink($maintFlag))
        ? ['success', 'De site is weer normaal bereikbaar. De databaseverbindingen zijn weer persistent.']
        : ['error', 'Kon het vlagbestand niet verwijderen: ' . htmlspecialchars($maintFlag) . '.'];
}

// Process backup creation
if ($action === 'backup') {
    $selectedDbs = Request::post('databases', []);
    $description = trim(Request::post('description', ''));

    if (empty($selectedDbs)) {
        $results[] = [
            'success' => false,
            'database' => '-',
            'message' => 'Geen databases geselecteerd'
        ];
    } else {
        foreach ($selectedDbs as $index) {
            if (!isset($foundDatabases[$index])) {
                $results[] = [
                    'success' => false,
                    'database' => "Index $index",
                    'message' => 'Database niet gevonden in configuratie'
                ];
                continue;
            }
            $db = $foundDatabases[$index];
            try {
                $result = $backupService->createBackup($db, $description);
                // Ensure database name is always set
                if (!isset($result['database'])) {
                    $result['database'] = $db['name'] ?? $db['title'] ?? 'onbekend';
                }
                $results[] = $result;
            } catch (\Throwable $e) {
                $results[] = [
                    'success' => false,
                    'database' => $db['name'] ?? $db['title'] ?? 'onbekend',
                    'message' => 'Fout: ' . $e->getMessage(),
                    'debug' => [
                        'exception' => get_class($e),
                        'file' => $e->getFile() . ':' . $e->getLine()
                    ]
                ];
            }
        }
    }
    $tab = 'create';
}

// Process restore request
if ($action === 'restore' && !empty($selectedFile)) {
    $backupPath = $backupDir . '/' . basename($selectedFile);
    $preRestoreDescription = trim(Request::post('preRestoreDescription', ''));

    if (!file_exists($backupPath)) {
        $restoreResult = ['success' => false, 'message' => 'Backup bestand niet gevonden'];
    } else {
        $restoreResult = restoreBackup($backupPath, $dbPathMap, $siteRoot, $dbDir, $backupService, $preRestoreDescription);
    }
    $tab = 'manage';
}

// Process delete request
$deleteFile = Request::query('file', '');
if ($action === 'delete' && !empty($deleteFile)) {
    $fileToDelete = basename($deleteFile);
    $backupService->deleteBackup($fileToDelete);
    header('Location: tools_backup.php?tab=manage');
    exit;
}

// Handle description update
$descFile = Request::post('file', '');
$descText = Request::post('description', '');
if ($action === 'update_description' && $descFile !== '') {
    $file = basename($descFile);
    $newDescription = trim($descText);
    $backupService->updateDescription($file, $newDescription);
    header('Location: tools_backup.php?tab=manage');
    exit;
}

/**
 * Restore a backup file
 */
function restoreBackup(string $backupPath, array $dbPathMap, string $siteRoot, string $dbDir, BackupService $backupService, string $preRestoreDescription = ''): array
{
    $filename = basename($backupPath);
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    if (preg_match('/^(\d{4}-\d{2}-\d{2}-\d{2}-\d{2})_(.+)_backup\.' . preg_quote($ext, '/') . '$/', $filename, $matches)) {
        $backupTimestamp = $matches[1];
        $dbName = strtolower($matches[2]);
    } else {
        return ['success' => false, 'message' => 'Ongeldig backup bestandsformaat: ' . $filename];
    }

    switch ($ext) {
        case 'sqlite':
        case 'db':
        case 'mdb':
        case 'accdb':
            return restoreFileDatabase($backupPath, $dbName, $dbPathMap, $dbDir, '.' . $ext, $backupTimestamp, $backupService, $preRestoreDescription);
        case 'sql':
            return restoreSqlDump($backupPath, $dbName, $backupTimestamp);
        default:
            return ['success' => false, 'message' => 'Onbekend backup type: ' . $ext];
    }
}

/**
 * Restore a file-based database (SQLite, Access)
 */
function restoreFileDatabase(string $backupPath, string $dbName, array $dbPathMap, string $dbDir, string $ext, string $backupTimestamp, BackupService $backupService, string $preRestoreDescription = ''): array
{
    $targetPath = $dbPathMap[$dbName] ?? null;

    if (!$targetPath) {
        $possiblePaths = glob($dbDir . '/' . $dbName . '.*');
        if (!empty($possiblePaths)) {
            $targetPath = $possiblePaths[0];
        } else {
            $targetPath = $dbDir . '/' . $dbName . $ext;
        }
    }

    // Een Access-bestand dat een ander proces open heeft, wordt zonder melding overschreven; dat proces leest daarna een onbekende
    // database-indeling of schrijft in de teruggezette database. Met blijvende verbindingen heeft elk werkproces hem open: eerst vrijgeven.
    if (in_array(strtolower($ext), ['.mdb', '.accdb'], true) && file_exists($targetPath)) {
        \App\Library\Database::closeAll(); // de eigen verbindingen van dit verzoek (tijdens onderhoud niet persistent)
        if (\App\Library\DatabaseRelease::inUse($targetPath)) {
            return ['success' => false, 'message' => 'De database ' . basename($targetPath) . ' is nog in gebruik, dus terugzetten kan niet: '
                . 'een werkproces heeft hem open en zou daarna in de teruggezette database schrijven. Geef hem eerst vrij met Vrijgeven '
                . '(tabblad Backup maken) en wacht tot de status Vrij is; zet daarna terug.'];
        }
    }

    $targetDir = dirname($targetPath);
    if (!is_dir($targetDir)) {
        if (!@mkdir($targetDir, 0755, true)) {
            return ['success' => false, 'message' => 'Kan doelmap niet aanmaken: ' . $targetDir];
        }
    }

    if (file_exists($targetPath)) {
        $timestamp = date('Y-m-d-H-i');
        // Create pre-restore backup with proper naming convention
        $preRestoreFilename = $timestamp . '_' . $dbName . '_backup' . $ext;
        $backupDir = $backupService->getBackupDir();
        $preRestoreBackup = $backupDir . '/' . $preRestoreFilename;

        // For SQLite: checkpoint WAL so all data is flushed before copying
        if (in_array(strtolower($ext), ['.sqlite', '.sqlite3', '.db'])) {
            try {
                $pdo = new \PDO('sqlite:' . $targetPath);
                $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $pdo = null;
            } catch (\Throwable $e) {
                return ['success' => false, 'message' => 'WAL-checkpoint mislukt vóór de veiligheidskopie: ' . $e->getMessage()];
            }
        }

        if (!@copy($targetPath, $preRestoreBackup)) {
            return ['success' => false, 'message' => 'Kan huidige database niet backuppen voor herstel'];
        }

        // Register the pre-restore backup with description
        $backupService->updateDescription($preRestoreFilename, $preRestoreDescription);
    }

    if (@copy($backupPath, $targetPath)) {
        $displayTimestamp = $backupTimestamp;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})-(\d{2})-(\d{2})$/', $backupTimestamp, $m)) {
            $displayTimestamp = "{$m[3]}-{$m[2]}-{$m[1]} {$m[4]}:{$m[5]}";
        }
        return [
            'success' => true,
            'message' => 'Database hersteld naar versie ' . $displayTimestamp,
            'target' => basename($targetPath)
        ];
    } else {
        return ['success' => false, 'message' => 'Kon backup niet kopiëren naar: ' . basename($targetPath)];
    }
}

/**
 * Restore SQL dump (MySQL, PostgreSQL, SQL Server)
 */
function restoreSqlDump(string $backupPath, string $dbName, string $backupTimestamp): array
{
    $dbType = (string) \App\Library\Settings::get('db_type');
    $host = ((string) \App\Library\Settings::get('db_host') ?: 'localhost');
    $database = ((string) \App\Library\Settings::get('db_name') ?: $dbName);
    $user = (string) \App\Library\Settings::get('db_user');
    $password = (string) \App\Library\Settings::get('db_password');

    if (empty($user)) {
        return ['success' => false, 'message' => 'Database gebruiker niet geconfigureerd (DB_USER)'];
    }

    switch ($dbType) {
        case 'mysql':
        case 'mariadb':
            $port = ((string) ((int) \App\Library\Settings::get('db_port') ?: 3306));
            $cmd = sprintf('mysql --host=%s --port=%s --user=%s --password=%s %s < %s 2>&1',
                escapeshellarg($host), escapeshellarg($port), escapeshellarg($user),
                escapeshellarg($password), escapeshellarg($database), escapeshellarg($backupPath));
            break;
        case 'pgsql':
        case 'postgresql':
            $port = ((string) ((int) \App\Library\Settings::get('db_port') ?: 5432));
            $cmd = sprintf('PGPASSWORD=%s psql --host=%s --port=%s --username=%s --dbname=%s --file=%s 2>&1',
                escapeshellarg($password), escapeshellarg($host), escapeshellarg($port),
                escapeshellarg($user), escapeshellarg($database), escapeshellarg($backupPath));
            break;
        case 'sqlserver':
        case 'mssql':
            $cmd = sprintf('sqlcmd -S %s -U %s -P %s -d %s -i %s 2>&1',
                escapeshellarg($host), escapeshellarg($user), escapeshellarg($password),
                escapeshellarg($database), escapeshellarg($backupPath));
            break;
        default:
            return ['success' => false, 'message' => 'Onbekend database type: ' . $dbType];
    }

    exec($cmd, $output, $returnCode);

    if ($returnCode === 0) {
        $displayTimestamp = $backupTimestamp;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})-(\d{2})-(\d{2})$/', $backupTimestamp, $m)) {
            $displayTimestamp = "{$m[3]}-{$m[2]}-{$m[1]} {$m[4]}:{$m[5]}";
        }
        return ['success' => true, 'message' => 'Database hersteld naar versie ' . $displayTimestamp, 'target' => $database];
    } else {
        return ['success' => false, 'message' => 'Import mislukt: ' . implode(' ', $output)];
    }
}

/**
 * Format file size for display
 */
function formatSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    }
    return $bytes . ' bytes';
}

/**
 * Get backup type description
 */
function getBackupTypeLabel(string $ext): string
{
    return match(strtolower($ext)) {
        'sqlite', 'db' => 'SQLite',
        'mdb', 'accdb' => 'MS Access',
        'sql' => 'SQL Dump',
        default => strtoupper($ext)
    };
}

// Get all backups
$backupFiles = $backupService->getAllBackups();

// Output HTML
cma_html_header('Database beheer');
echo '<BODY class="contentbody tools tool-backup backup">';
ToolbarHelper::tool('Database beheer', 'Databases vrijgeven, back-ups maken en terugzetten');
echo '<div id="c" class="tools">';

// ---- Database vrijgeven (voor backup en herstel van een Access-bestand) ------------------------------
$releaseOn = is_file($maintFlag);
if ($releaseNotice !== null) {
    echo '<lib-message type="' . $releaseNotice[0] . '" closable>' . $releaseNotice[1] . '</lib-message>';
}
// De status per Access-database (vergrendelingsbestand .ldb) staat als kolom in de lijst van het tabblad "Backup maken"; "Vrijgeven" is een knop per rij.
$dbStatus = DatabaseRelease::status();
$selfUsed = ['users'];   // de CMA zelf: inloggen en rechten lezen uit de users-database terwijl je deze pagina bekijkt


// Tab navigation using cma-tabs component
$selectedTab = $tab === 'manage' ? 1 : 0;
echo '<cma-tabs id="backupTabs" selected="' . $selectedTab . '">';
echo '<tab-item title="Backup maken" data-count="' . count($foundDatabases) . '"></tab-item>';
echo '<tab-item title="Backups beheren" data-count="' . count($backupFiles) . '"></tab-item>';
echo '</cma-tabs>';

// ========== CREATE TAB ==========
echo '<div id="tabCreate"' . ($tab === 'create' ? '' : ' hidden') . '>';
{
    // Show results if any
    if (!empty($results)) {
        $successCount = count(array_filter($results, fn($r) => $r['success']));
        $failCount = count($results) - $successCount;

        if ($failCount === 0) {
            echo '<lib-message type="success">' . $successCount . ' backup(s) succesvol aangemaakt</lib-message>';
        } elseif ($successCount === 0) {
            echo '<lib-message type="error">Alle backups mislukt</lib-message>';
        } else {
            echo '<lib-message type="warning">' . $successCount . ' succesvol, ' . $failCount . ' mislukt</lib-message>';
        }

        echo '<lib-table><table class="listtable">';
        echo '<thead><tr><th>Database</th><th>Status</th><th>Bestand</th><th>Grootte</th></tr></thead>';
        echo '<tbody>';
        foreach ($results as $result) {
            echo '<tr>';
            echo '<td>' . htmlspecialchars($result['database']) . '</td>';
            if ($result['success']) {
                echo '<td class="status ok">Gelukt</td>';
                echo '<td>' . htmlspecialchars($result['file'] ?? '') . '</td>';
                echo '<td>' . formatSize($result['size'] ?? 0) . '</td>';
            } else {
                echo '<td class="status fail">Mislukt</td>';
                echo '<td colspan="2">';
                echo htmlspecialchars($result['message']);
                // Show debug info if available
                if (!empty($result['debug'])) {
                    echo '<div class="debug-info">';
                    if (!empty($result['debug']['configPath'])) {
                        echo 'Config path: ' . htmlspecialchars($result['debug']['configPath']) . '<br>';
                    }
                    if (!empty($result['debug']['connectionString'])) {
                        echo 'Connection: ' . htmlspecialchars($result['debug']['connectionString']) . '<br>';
                    }
                    if (!empty($result['debug']['sourcePath'])) {
                        echo 'Source: ' . htmlspecialchars($result['debug']['sourcePath']);
                    }
                    echo '</div>';
                }
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></lib-table>';
    }

    // Show database selection form

    if (empty($foundDatabases)) {
        echo '<lib-message type="warning">Geen databases gevonden</lib-message>';
    } else {
        // Eén lijst voor backup én vrijgeven: de status en de knop "Vrijgeven" staan per database in de rij. Vrijgeven werkt voor de hele site
        // (onderhoudsvlag + app-pool herstarten), dus de knoppen horen bij losse formulieren buiten het backup-formulier (attribuut form=).
        $dbStatusLower = array_change_key_case($dbStatus, CASE_LOWER);
        $dataLocked = 0;
        foreach ($dbStatusLower as $statusNaam => $statusRij) {
            if ($statusRij['exists'] && $statusRij['locked'] && !in_array((string) $statusNaam, $selfUsed, true)) {
                $dataLocked++;
            }
        }
        echo '<p class="backup-vrijgeven-uitleg">Voor een backup, een herstel, een compact of het kopiëren van een <code>.mdb</code>-bestand mag niemand de database open hebben. '
           . 'Staat een database op <span class="cma-tool__strong">In gebruik</span>, dan zet <span class="cma-tool__strong">Vrijgeven</span> de site in onderhoud en laat IIS de werkprocessen herstarten '
           . '(persistente verbindingen). Ververs daarna de lijst tot de status <span class="cma-tool__strong">Vrij</span> is. '
           . 'De users-database gebruikt de CMA zelf en kan niet worden vrijgegeven.</p>';
        echo '<form id="releaseForm" method="post"><input type="hidden" name="action" value="release">'
           . '<input type="hidden" name="message" value="' . htmlspecialchars('Wij voeren onderhoud aan de database uit. De site is zo weer beschikbaar.') . '"></form>';
        echo '<div class="backup-vrijgeven">';
        echo '<a class="btn" href="?tab=create"><span class="lnr lnr-sync"></span> Opnieuw controleren</a>';
        if ($releaseOn) {
            echo '<form method="post"><input type="hidden" name="action" value="release_off"><button type="submit" class="btn"><span class="lnr lnr-checkmark-circle"></span> Weer starten</button></form>';
            echo ($dataLocked === 0
                ? '<span class="tool-status-ok"><span class="cma-tool__strong">Alle databases buiten de CMA zelf zijn vrij.</span></span>'
                : '<span class="tool-status-waarsch">' . $dataLocked . ' database(s) nog in gebruik: wacht enkele seconden en controleer opnieuw.</span>');
        }
        echo '</div>';

        echo '<form method="post" action="">';
        echo '<input type="hidden" name="action" value="backup">';

        echo '<lib-table resizable>';
        echo'<table >';
        echo '<thead><tr>';
        echo '<th data-no-filter class="col-check"><input type="checkbox" id="selectAll" onclick="toggleAll(this)"></th>';
        echo '<th>Database</th>';
        echo '<th>Type</th>';
        echo '<th>Bestand/Locatie</th>';
        echo '<th data-type="number">Grootte</th>';
        echo '<th>Status</th>';
        echo '<th data-no-filter>Vrijgeven</th>';
        echo '</tr></thead>';
        echo '<tbody>';

        foreach ($foundDatabases as $index => $db) {
            $exists = !empty($db['path']) && file_exists($db['path']);
            $typeLabel = match(strtolower($db['type'])) {
                'sqlite' => 'SQLite',
                'access' => 'MS Access',
                'mysql', 'mariadb' => 'MySQL',
                'pgsql', 'postgresql' => 'PostgreSQL',
                'sqlserver', 'mssql' => 'SQL Server',
                default => ucfirst($db['type'])
            };

            echo '<tr>';
            echo '<td><input type="checkbox" name="databases[]" value="' . $index . '"' . ($exists ? '' : ' disabled') . '></td>';
            echo '<td><span class="cma-tool__strong">' . htmlspecialchars($db['title'] ?? $db['name']) . '</span></td>';
            echo '<td><span class="lnr lnr-database"></span>' . $typeLabel . '</td>';

            if (!empty($db['path'])) {
                echo '<td class="col-path">' . htmlspecialchars(basename($db['path'])) . '</td>';
            } else {
                echo '<td><span class="text-muted">Server database</span></td>';
            }

            if ($exists) {
                $size = filesize($db['path']);
                echo '<td data-sort-value="' . $size . '">' . formatSize($size) . '</td>';
            } else {
                echo '<td data-sort-value="0">-</td>';
            }

            // Status (vergrendelingsbestand) en de knop om de database vrij te geven
            $st = $dbStatusLower[strtolower((string) ($db['name'] ?? ''))] ?? null;
            $own = in_array(strtolower((string) ($db['name'] ?? '')), $selfUsed, true);
            if ($st === null) {
                echo '<td data-sort-value="3"><span class="text-muted">-</span></td><td></td>';
            } elseif (!$st['exists']) {
                echo '<td data-sort-value="2"><span class="tool-status-waarsch">bestand niet gevonden</span></td><td></td>';
            } elseif (!$st['locked']) {
                echo '<td data-sort-value="0"><span class="tool-status-ok"><span class="cma-tool__strong">Vrij</span></span></td><td></td>';
            } else {
                echo '<td data-sort-value="1"><span class="tool-status-waarsch"><span class="cma-tool__strong">In gebruik</span></span> (sinds ' . htmlspecialchars(date('H:i:s', $st['lockSince'])) . ')</td>';
                echo $own
                    ? '<td><span class="text-muted" title="De CMA gebruikt deze database zelf, ook voor deze pagina.">Niet mogelijk</span></td>'
                    : '<td><button type="submit" form="releaseForm" class="btn btn-primary btn-rij" title="De site in onderhoud zetten en de app-pool herstarten"><span class="lnr lnr-lock"></span> Vrijgeven</button></td>';
            }

            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</lib-table>';

        echo '<div class="backup-form">';
        echo '<label for="description">Omschrijving (optioneel):</label>';
        echo '<input type="text" name="description" id="description" placeholder="Bijv. backup voor update of backup voor migratie" class="backup-input">';
        echo '<button type="submit" id="backupBtn" class="btn btn-primary" disabled><span class="lnr lnr-download"></span> Backup maken</button>';
        echo '</div>';
        echo '</form>';
    }
}
echo '</div>'; // End tabCreate

// ========== MANAGE TAB ==========
echo '<div id="tabManage"' . ($tab === 'manage' ? '' : ' hidden') . '>';
{
    // Show restore result if any
    if ($restoreResult !== null) {
        $msgType = $restoreResult['success'] ? 'success' : 'error';
        $message = htmlspecialchars($restoreResult['message']);
        if ($restoreResult['success'] && !empty($restoreResult['target'])) {
            $message .= ' (' . htmlspecialchars($restoreResult['target']) . ')';
        }
        echo '<lib-message type="' . $msgType . '">' . $message . '</lib-message>';
    }

    // If a file is selected for restore, show confirmation
    if (!empty($selectedFile) && $action !== 'restore') {
        $backupPath = $backupDir . '/' . basename($selectedFile);

        if (file_exists($backupPath)) {
            $fileInfo = [
                'name' => basename($backupPath),
                'size' => filesize($backupPath),
                'modified' => filemtime($backupPath),
                'ext' => pathinfo($backupPath, PATHINFO_EXTENSION)
            ];

            $backupMeta = $backupService->getBackupInfo($fileInfo['name']);
            $description = $backupMeta['description'] ?? '';

            $dbNameFromFile = '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}-\d{2}-\d{2}_(.+)_backup\./', $fileInfo['name'], $matches)) {
                $dbNameFromFile = $matches[1];
            }

            echo '<h3>Backup herstellen</h3>';

            echo '<lib-message type="warning">';
            echo '<span class="cma-tool__strong">Let op:</span> Het herstellen van een backup overschrijft de huidige database. ';
            echo 'Er wordt automatisch een backup gemaakt van de huidige database voordat het herstel plaatsvindt.';
            echo '</lib-message>';

            echo '<div class="backup-details">';
            echo '<table>';
            echo '<tr><td>Bestand:</td><td>' . htmlspecialchars($fileInfo['name']) . '</td></tr>';
            echo '<tr><td>Database:</td><td><span class="cma-tool__strong">' . htmlspecialchars($dbNameFromFile) . '</span></td></tr>';
            if (!empty($description)) {
                echo '<tr><td>Omschrijving:</td><td>' . htmlspecialchars($description) . '</td></tr>';
            }
            echo '<tr><td>Type:</td><td>' . getBackupTypeLabel($fileInfo['ext']) . '</td></tr>';
            echo '<tr><td>Grootte:</td><td>' . formatSize($fileInfo['size']) . '</td></tr>';
            echo '<tr><td>Datum:</td><td>' . \App\Library\Date::displayDate($fileInfo['modified'], true) . '</td></tr>';
            echo '</table>';
            echo '</div>';

            // Generate default description for pre-restore backup
            $preRestoreDesc = 'Automatische backup vóór herstel op ' . \App\Library\Date::displayDate(time(), true);

            echo '<form method="post" action="" id="restoreForm" class="restore-form">';
            echo '<input type="hidden" name="action" value="restore">';
            echo '<input type="hidden" name="file" value="' . htmlspecialchars($selectedFile) . '">';
            echo '<div class="form-field">';
            echo '<label for="preRestoreDescription">Omschrijving huidige versie (vóór herstel):</label>';
            echo '<input type="text" name="preRestoreDescription" id="preRestoreDescription" value="' . htmlspecialchars($preRestoreDesc) . '" class="backup-input">';
            echo '</div>';
            echo '<button type="submit" class="btn btn-primary"><span class="lnr lnr-undo"></span> Backup herstellen</button>';
            echo ' <a href="?tab=manage" class="btn">Annuleren</a>';
            echo '</form>';
        } else {
            echo '<lib-message type="error">Backup bestand niet gevonden: ' . htmlspecialchars($selectedFile) . '</lib-message>';
        }
    } else {
        // Show list of backups

        if (empty($backupFiles)) {
            echo '<div class="backup-leeg">';
            echo '<p class="text-muted">Geen backups gevonden in /backup</p>';
            echo '<p><a href="?tab=create" class="btn btn-primary"><span class="lnr lnr-download"></span> Backup maken</a></p>';
            echo '</div>';
        } else {
            echo '<lib-table resizable>';
            echo'<table >';
            echo '<thead><tr><th>Bestand</th><th>Omschrijving</th><th>Type</th><th data-type="number">Grootte</th><th data-type="date">Datum</th><th data-no-filter>Acties</th></tr></thead>';
            echo '<tbody>';
            foreach ($backupFiles as $file) {
                $hasDescription = !empty($file['description']);
                echo '<tr>';
                echo '<td>' . htmlspecialchars($file['name']) . '</td>';
                echo '<td><span class="backup-description">' . htmlspecialchars($file['description'] ?? '') . '</span></td>';
                echo '<td>' . getBackupTypeLabel($file['ext']) . '</td>';
                echo '<td data-sort-value="' . $file['size'] . '">' . formatSize($file['size']) . '</td>';
                echo '<td data-sort-value="' . $file['modified'] . '">' . \App\Library\Date::displayDate($file['modified'], true) . '</td>';
                echo '<td class="col-actions">';
                echo '<button type="button" class="btn btn-sm btn-primary btn-edit-description" data-file="' . htmlspecialchars($file['name']) . '" data-description="' . htmlspecialchars($file['description'] ?? '') . '" title="Omschrijving bewerken"><span class="lnr lnr-pencil"></span></button> ';
                echo '<a href="?tab=manage&file=' . urlencode($file['name']) . '" class="btn btn-sm btn-primary" title="Herstellen"><span class="lnr lnr-undo"></span></a> ';
                echo '<a href="?tab=manage&action=delete&file=' . urlencode($file['name']) . '" class="btn btn-sm btn-primary btn-delete-backup" title="Verwijderen"><span class="lnr lnr-trash"></span></a>';
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
            echo '</lib-table>';
        }
    }
}
echo '</div>'; // End tabManage

?>

<script>
function toggleAll(checkbox) {
    var checkboxes = document.querySelectorAll('input[name="databases[]"]');
    checkboxes.forEach(function(cb) {
        if (!cb.disabled) {
            cb.checked = checkbox.checked;
        }
    });
    updateButtonState();
}

function updateButtonState() {
    var checkboxes = document.querySelectorAll('input[name="databases[]"]');
    var submitBtn = document.getElementById("backupBtn");
    if (submitBtn) {
        var anyChecked = Array.from(checkboxes).some(function(cb) { return cb.checked && !cb.disabled; });
        submitBtn.disabled = !anyChecked;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Tab navigation - toggle visibility without page refresh
    var tabs = document.getElementById('backupTabs');
    var tabCreate = document.getElementById('tabCreate');
    var tabManage = document.getElementById('tabManage');
    if (tabs && tabCreate && tabManage) {
        tabs.addEventListener('tab-select', function(e) {
            var index = e.detail.index;
            tabCreate.hidden = index !== 0;
            tabManage.hidden = index === 0;
            // Update URL without reload (for bookmarking/refresh)
            var tabParam = index === 0 ? 'create' : 'manage';
            history.replaceState(null, '', '?tab=' + tabParam);
        });
    }

    // Attach checkbox listeners
    document.querySelectorAll('input[name="databases[]"]').forEach(function(cb) {
        cb.addEventListener("change", updateButtonState);
    });

    // Delete backup confirmation
    document.querySelectorAll('.btn-delete-backup').forEach(function(btn) {
        btn.addEventListener('click', async function(e) {
            e.preventDefault();
            var confirmed = await libConfirm("Deze backup verwijderen?", {
                title: "Backup verwijderen",
                confirmText: "Verwijderen",
                cancelText: "Annuleren",
                type: "danger"
            });
            if (confirmed) {
                window.location.href = this.href;
            }
        });
    });

    // Restore confirmation
    var restoreForm = document.getElementById('restoreForm');
    if (restoreForm) {
        restoreForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            var confirmed = await libConfirm("Deze backup herstellen? Dit overschrijft de huidige database.", {
                title: "Backup herstellen",
                confirmText: "Herstellen",
                cancelText: "Annuleren",
                type: "danger"
            });
            if (confirmed) {
                this.submit();
            }
        });
    }

    // Edit description
    document.querySelectorAll('.btn-edit-description').forEach(function(btn) {
        btn.addEventListener('click', async function(e) {
            e.preventDefault();
            e.stopPropagation();
            var file = this.dataset.file;
            var currentDesc = this.dataset.description || '';
            var newDesc = await libPrompt("Omschrijving voor backup:", { title: 'Backup omschrijving', defaultValue: currentDesc });
            if (newDesc !== null) {
                var form = document.createElement('form');
                form.method = 'post';
                form.innerHTML = '<input type="hidden" name="action" value="update_description">' +
                    '<input type="hidden" name="file" value="' + file + '">' +
                    '<input type="hidden" name="description" value="' + newDesc.replace(/"/g, '&quot;') + '">';
                document.body.appendChild(form);
                form.submit();
            }
        });
    });
});
</script>


<?php
echo '</div></BODY></HTML>';
