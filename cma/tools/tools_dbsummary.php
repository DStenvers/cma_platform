<?php
/**
 * Database Summary Tool
 * Shows database structure using PDO with Access support via Database helper.
 */
use App\Library\Database;
use App\Library\Request;
use App\Library\Response;
use Cma\CmaRepository;
use Cma\SchemaHelper;
use Cma\ToolbarHelper;

require_once __DIR__ . '/../bootstrap.inc';
use App\Library\SQL;

Response::noCache();

require_once __DIR__ . '/dbsummary_helpers.php';

$intDatabase = Request::post('Database', Request::query('Database', ''));
$bJSON = Request::query('JSON', '') !== '';
$isAjax = Request::query('ajax', '') === '1';
$exportFormat = Request::query('export', '');

// Auto-select if only one database available
$databases = CmaRepository::getSelectableDatabases();
if ($intDatabase === '' && count($databases) === 1) {
    $intDatabase = (string)$databases[0]['id'];
}

// Export request - return schema as JSON/XML/TXT download
if ($exportFormat !== '' && $intDatabase !== '') {
    $dbConfig = \Cma\ConfigLoader::getDatabase((int)$intDatabase);
    $dbTitle = $dbConfig['title'] ?? $dbConfig['name'] ?? ('Database ' . $intDatabase);
    $connName = $dbConfig['name'] ?? null;
    $schemaConn = $connName ?: CmaRepository::getResolvedConnectionString((int)$intDatabase);

    // Build schema data
    $schema = ['database' => $dbTitle, 'tables' => []];
    $tablesData = SchemaHelper::getTables($schemaConn);
    $conn = Database::getConnection($schemaConn);

    foreach ($tablesData as $tbl) {
        $tableName = $tbl['name'];
        $columns = SchemaHelper::getColumns($schemaConn, $tableName, true);
        $telling = dbsummary_aantal($conn, $tableName);
        $schema['tables'][] = [
            'name' => $tableName,
            'recordCount' => $telling['aantal'],
            'countError' => $telling['reden'] !== '' ? $telling['reden'] : null,
            'columns' => array_map(function($c) {
                return [
                    'name' => $c['name'],
                    'type' => $c['dataTypeName'],
                    'sqlType' => $c['sqlTypeName'] ?? '',
                    'length' => $c['length'],
                    'nullable' => $c['nullable'],
                    'description' => $c['description'] ?? ''
                ];
            }, $columns)
        ];
    }

    $filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $dbTitle) . '_schema';

    if ($exportFormat === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.json"');
        echo json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    } elseif ($exportFormat === 'xml') {
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.xml"');
        $xml = new \SimpleXMLElement('<database/>');
        $xml->addAttribute('name', $schema['database']);
        foreach ($schema['tables'] as $tbl) {
            $tblEl = $xml->addChild('table');
            $tblEl->addAttribute('name', $tbl['name']);
            $tblEl->addAttribute('recordCount', $tbl['recordCount']);
            foreach ($tbl['columns'] as $col) {
                $colEl = $tblEl->addChild('column');
                $colEl->addAttribute('name', $col['name']);
                $colEl->addAttribute('type', $col['type']);
                if ($col['sqlType']) $colEl->addAttribute('sqlType', $col['sqlType']);
                if ($col['length']) $colEl->addAttribute('length', $col['length']);
                $colEl->addAttribute('nullable', $col['nullable'] ? 'true' : 'false');
                if ($col['description']) $colEl->addChild('description', htmlspecialchars($col['description']));
            }
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $dom->loadXML($xml->asXML());
        echo $dom->saveXML();
    } elseif ($exportFormat === 'txt') {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.txt"');
        $out = "Database: {$schema['database']}\n";
        $out .= str_repeat('=', 60) . "\n\n";
        foreach ($schema['tables'] as $tbl) {
            $out .= "{$tbl['name']} ({$tbl['recordCount']} records)\n";
            $out .= str_repeat('-', 60) . "\n";
            foreach ($tbl['columns'] as $col) {
                $type = $col['type'];
                if ($col['length']) $type .= '(' . $col['length'] . ')';
                $nullable = $col['nullable'] ? 'NULL' : 'NOT NULL';
                $desc = $col['description'] ? '  // ' . $col['description'] : '';
                $out .= sprintf("  %-30s %-20s %s%s\n", $col['name'], $type, $nullable, $desc);
            }
            $out .= "\n";
        }
        echo $out;
    }
    exit;
}

// AJAX request - de eerste 10 records van EEN tabel, alle kolommen.
//
// De structuurweergave vertelt hoe een tabel eruitziet, niet wat erin staat. Bij het
// uitzoeken van een melding is dat net het stuk dat je mist: is die kolom eigenlijk wel
// gevuld, staat er "0" of NULL, hoe ziet een datum er echt uit. Vandaar een uitklapper
// per tabel in plaats van een tweede tool.
if ($isAjax && $intDatabase !== '' && Request::query('sample', '') !== '') {
    header('Content-Type: text/html; charset=utf-8');

    $sampleTable = Request::query('sample', '');
    $dbConfig = \Cma\ConfigLoader::getDatabase((int)$intDatabase);
    $connName = $dbConfig['name'] ?? null;

    try {
        $schemaConn = $connName ?: CmaRepository::getResolvedConnectionString((int)$intDatabase);

        // De tabelnaam komt uit de URL en gaat zo de query in. Hij moet daarom letterlijk
        // voorkomen in de lijst die SchemaHelper zelf teruggeeft - niet "geschoond", want
        // dan zou een naam die er nét naast zit alsnog uitgevoerd worden.
        $bekend = array_column(SchemaHelper::getTables($schemaConn), 'name');
        if (!in_array($sampleTable, $bekend, true)) {
            echo '<lib-message type="error">Onbekende tabel.</lib-message>';
            exit;
        }

        $sql = SQL::processSQL($schemaConn, 'SELECT TOP ' . DBSUMMARY_SAMPLE_ROWS . ' * FROM [' . $sampleTable . ']');
        $rs = Database::openRS($sql, $schemaConn, adOpenForwardOnly);
        $rijen = [];
        if ($rs !== null) {
            while (count($rijen) < DBSUMMARY_SAMPLE_ROWS) {
                $rij = $rs->fetch(PDO::FETCH_ASSOC);
                if ($rij === false || $rij === null) {
                    break;
                }
                $rijen[] = $rij;
            }
        }

        if (empty($rijen)) {
            echo '<div class="db-sample-empty">Geen records.</div>';
            exit;
        }

        // Alle kolommen, dus dit wordt breed. De omhullende div scrollt horizontaal zodat
        // de structuurtabel eronder niet meeschuift.
        $uit = '<div class="db-sample"><lib-table export="n"><table class="db-summary-table db-sample-table"><thead><tr>';
        foreach (array_keys($rijen[0]) as $kolom) {
            $uit .= '<th>' . htmlspecialchars((string)$kolom) . '</th>';
        }
        $uit .= '</tr></thead><tbody>';
        foreach ($rijen as $rij) {
            $uit .= '<tr>';
            foreach ($rij as $waarde) {
                $uit .= '<td>' . dbsummary_sample_cell($waarde) . '</td>';
            }
            $uit .= '</tr>';
        }
        $uit .= '</tbody></table></lib-table></div>';
        echo $uit;
    } catch (\Throwable $e) {
        echo '<lib-message type="error">' . htmlspecialchars($e->getMessage()) . '</lib-message>';
    }
    exit;
}

// AJAX request - return just the data
if ($isAjax && $intDatabase !== '') {
    header('Content-Type: text/html; charset=utf-8');

    // Get database info for context
    $dbConfig = \Cma\ConfigLoader::getDatabase((int)$intDatabase);
    $dbTitle = $dbConfig['title'] ?? $dbConfig['name'] ?? ('Database ' . $intDatabase);
    $connName = $dbConfig['name'] ?? null;

    try {
        // Use connection name if available, otherwise resolved connection string
        $schemaConn = $connName ?: CmaRepository::getResolvedConnectionString((int)$intDatabase);

        // Get PDO connection for queries
        $conn = Database::getConnection($schemaConn);

        // Get tables via centralized SchemaHelper (handles all filtering)
        $tablesData = SchemaHelper::getTables($schemaConn);
        $tables = array_column($tablesData, 'name');

        if (empty($tables)) {
            $result = 'Geen tabellen gevonden';
        } else {
            // Check if this is an Access database for enhanced info
            $isAccess = Database::getDatabaseType($conn) === 'access';

            // For Access databases, get native ODBC connection for enhanced column info
            $nativeOdbc = null;
            if ($isAccess && function_exists('odbc_columns')) {
                // Get DSN from databases.json (single source of truth)
                $dsn = \App\Library\Database::getDsn($connName ?? 'data');
                if (empty($dsn)) {
                    $dsn = \App\Library\Database::getDsn('data');
                }
                if (!empty($dsn)) {
                    $nativeDsn = preg_replace('/^odbc:/i', '', $dsn);
                    $nativeOdbc = @odbc_connect($nativeDsn, '', '', SQL_CUR_USE_ODBC);
                }
            }

            // Indexen per tabel (alleen Access, via ADOX/PowerShell); null = niet te lezen
            $alleIndexen = $isAccess ? \Cma\Services\IndexAdvisor::existingIndexes($schemaConn) : null;
            $soortPerNaam = array_column($tablesData, 'type', 'name');
            // Relaties (Access via DAO/PowerShell, SQLite via PRAGMA); null = niet te lezen of niet ondersteund voor dit databasetype
            $dbType = Database::getDatabaseType($conn);
            $alleRelaties = \Cma\Services\RelatieLezer::relaties($schemaConn, $dbType, $conn, $tables);

            // Build detailed HTML output
            $colCount = $isAccess && $nativeOdbc ? 6 : 3;
            $output = '';
            if ($alleRelaties === null) {
                $output .= '<div class="db-indexen-leeg">' . ($isAccess ? 'Relaties zijn niet te lezen op deze server (DAO via PowerShell ontbreekt).'
                    : 'Relaties worden alleen getoond bij Access- en SQLite-databases.') . '</div>';
            }

            foreach ($tables as $tableName) {
                // Get record count
                $telling = dbsummary_aantal($conn, $tableName);
                $count = (int) $telling['aantal'];

                // De kop van elke tabel krijgt een uitklapper naar de eerste records. De
                // rij eronder blijft leeg tot er geklikt wordt: alle tabellen vooraf
                // uitlezen zou de pagina onbruikbaar traag maken.
                $veilig = htmlspecialchars($tableName, ENT_QUOTES);
                $output .= '<div class="db-tabelblok" id="' . dbsummary_tabel_anker($tableName) . '">';
                $output .= '<div class="db-table-head">' . htmlspecialchars($tableName) . (($soortPerNaam[$tableName] ?? 'TABLE') === 'VIEW' ? ' (query)' : '') . ' | '
                    . ($telling['aantal'] === null ? '<span title="' . htmlspecialchars($telling['reden'], ENT_QUOTES) . '">niet te tellen</span>' : $count . ' record(s)');
                if ($count > 0) {
                    $output .= ' | <a href="#" class="db-sample-link" data-table="' . $veilig
                        . '" onclick="return dbsToonRecords(this)">eerste '
                        . DBSUMMARY_SAMPLE_ROWS . ' records</a>';
                }
                $output .= '</div>';
                if ($count > 0) {
                    $output .= '<div class="db-sample-row" hidden><div></div></div>';
                }
                $isQuery = ($soortPerNaam[$tableName] ?? 'TABLE') === 'VIEW';
                $tabelIndexen = ($alleIndexen === null || $isQuery) ? null : ($alleIndexen[strtolower($tableName)] ?? []);
                $kopkolommen = dbsummary_index_kopkolommen($tabelIndexen ?? []);
                // Vaste kolombreedtes (zie de stijl hieronder): zo staan de kolommen van alle tabellen onder elkaar.
                $output .= '<lib-table export="n"><table class="db-summary-table db-structuur ' . ($isAccess && $nativeOdbc ? 'db-cols6' : 'db-cols3') . '">';

                if ($isAccess && $nativeOdbc) {
                    // Enhanced Access view with native ODBC
                    $output .= '<thead><tr><th>Naam</th><th>Type</th><th data-type="number">Grootte</th><th data-type="number">Decimalen</th><th title="Het veld mag leeg blijven (NULL)">Mag leeg</th><th>Beschrijving</th></tr></thead><tbody>';

                    $colResult = @odbc_columns($nativeOdbc, null, null, $tableName);
                    if ($colResult) {
                        while ($row = odbc_fetch_array($colResult)) {
                            $colName = $row['COLUMN_NAME'] ?? '';
                            $typeName = $row['TYPE_NAME'] ?? 'UNKNOWN';
                            $colSize = $row['COLUMN_SIZE'] ?? '';
                            $decimals = $row['DECIMAL_DIGITS'] ?? '';
                            // 0 decimalen zegt niets (integers, datums, tekst) — leeg laten.
                            if ($decimals === 0 || $decimals === '0') {
                                $decimals = '';
                            }
                            // NULLABLE: 0=NO, 1=YES, 2=UNKNOWN - cast to int as ODBC may return string
                            $nullableVal = (int)($row['NULLABLE'] ?? 1);
                            $nullable = $nullableVal === 0 ? 'Nee' : 'Ja';
                            // REMARKS: vaste buffer met rommel achter de tekst; zie dbsummary_remarks()
                            $remarks = dbsummary_remarks((string)($row['REMARKS'] ?? ''));

                            // Format type with size for string types
                            $typeDisplay = $typeName;
                            if (in_array(strtoupper($typeName), ['VARCHAR', 'CHAR', 'TEXT', 'LONGCHAR'])) {
                                if ($colSize && $colSize != 0) {
                                    $typeDisplay .= '(' . $colSize . ')';
                                }
                            }

                            $output .= '<tr>';
                            $output .= '<td>' . dbsummary_kolomnaam((string)$colName, $kopkolommen) . '</td>';
                            $output .= '<td nowrap>' . htmlspecialchars($typeDisplay) . '</td>';
                            $output .= '<td align="right">' . htmlspecialchars($colSize) . '</td>';
                            $output .= '<td align="right">' . htmlspecialchars($decimals) . '</td>';
                            $output .= '<td align="center">' . $nullable . '</td>';
                            $output .= '<td class="db-opmerking">' . htmlspecialchars($remarks) . '</td>';
                            $output .= '</tr>';
                        }
                        @odbc_free_result($colResult);
                    } else {
                        $output .= '<tr><td class="db-geen-kolommen" colspan="6">Kan kolommen niet ophalen</td></tr>';
                    }
                } else {
                    // Standard view using SchemaHelper (include hidden columns for full inspection)
                    $output .= '<thead><tr><th>Naam</th><th>Type</th><th title="Het veld mag leeg blijven (NULL)">Mag leeg</th></tr></thead><tbody>';

                    // Get columns via centralized SchemaHelper (includeHidden=true for full inspection)
                    $columns = SchemaHelper::getColumns($schemaConn, $tableName, true);

                    if (!empty($columns)) {
                        foreach ($columns as $col) {
                            $typeName = $col['dataTypeName'];
                            if ($col['length']) {
                                $typeName .= '(' . $col['length'] . ')';
                            }

                            $checked = $col['nullable'] ? ' checked' : '';

                            $output .= '<tr><td>' . dbsummary_kolomnaam((string)$col['name'], $kopkolommen) . '</td>';
                            $output .= '<td nowrap>' . htmlspecialchars($typeName) . '</td>';
                            $output .= '<td align="center"><input type="checkbox" onclick="return false"' . $checked . '></td></tr>';
                        }
                    } else {
                        $output .= '<tr><td class="db-geen-kolommen" colspan="3">Kan kolommen niet ophalen</td></tr>';
                    }
                }
                $output .= '</tbody></table></lib-table>';
                if ($isAccess && !$isQuery) {
                    // De index van een relatie heet in Access als de relatie en staat op de kant van "veel"; die blijft bij dubbele indexen staan.
                    $relatieIndexen = [];
                    foreach ($alleRelaties ?? [] as $r) {
                        if (strcasecmp($r['vreemdeTabel'], $tableName) === 0) {
                            $relatieIndexen[] = $r['naam'];
                        }
                    }
                    $output .= dbsummary_indexlijst($tabelIndexen, \Cma\Services\IndexAdvisor::dubbeleIndexen($tabelIndexen ?? [], $relatieIndexen));
                }
                if (!$isQuery) {
                    $output .= dbsummary_relatiediagram($alleRelaties, $tableName);
                    $output .= dbsummary_relatielijst($alleRelaties, $tableName);
                }
                $output .= '</div>';
            }

            // Close native ODBC connection
            if ($nativeOdbc) {
                @odbc_close($nativeOdbc);
            }

            $result = $output;
        }
    } catch (\Exception $e) {
        $result = '<p class="db-fout">Fout: ' . htmlspecialchars($e->getMessage()) . '</p>';
    }

    // Check for error messages and wrap in lib-message
    if (strpos($result, 'Geen tabellen gevonden') !== false) {
        echo '<lib-message type="warning">Geen tabellen gevonden in database: ' . htmlspecialchars($dbTitle) . '</lib-message>';
    } elseif (strpos($result, 'niet gevonden') !== false || strpos($result, 'niet geconfigureerd') !== false) {
        echo '<lib-message type="error">' . strip_tags($result) . ' (' . htmlspecialchars($dbTitle) . ')</lib-message>';
    } elseif (strpos($result, 'Fout:') !== false || strpos($result, 'color:red') !== false) {
        echo '<lib-message type="error">' . strip_tags($result) . '</lib-message>';
    } else {
        echo $result;
    }
    exit;
}

if (!$bJSON) {
    // Get database title for toolbar if database is selected
    $toolbarTitle = 'Database structuur';
    if ($intDatabase !== '') {
        $dbConfig = \Cma\ConfigLoader::getDatabase((int)$intDatabase);
        $dbName = $dbConfig['title'] ?? $dbConfig['name'] ?? ('Database ' . $intDatabase);
        $toolbarTitle = 'Database structuur | ' . $dbName;
    }

    cma_html_header('Database structuur', '', false);
    ToolbarHelper::writeJS();
    echo '</HEAD><BODY class="contentbody tools tool-dbsummary">';
    ToolbarHelper::start(true);
    ToolbarHelper::title($toolbarTitle);
    ToolbarHelper::separator();
    ToolbarHelper::status('Tabellen, kolommen, recordaantallen, indexen en relaties');
    if ($intDatabase !== '') {
        ToolbarHelper::startRight();
        $exportBase = 'tools_dbsummary.php?Database=' . urlencode($intDatabase) . '&export=';
        ToolbarHelper::button($exportBase . 'json', '', true, 'JSON', 'Exporteer als JSON');
        ToolbarHelper::button($exportBase . 'xml', '', true, 'XML', 'Exporteer als XML');
        ToolbarHelper::button($exportBase . 'txt', '', true, 'TXT', 'Exporteer als tekst');
    }
    ToolbarHelper::end();
    echo '<div id="c" class="tools">';
}

if ($intDatabase === '') {
    // Show database selection form (only if multiple databases)
    echo '<FORM action="tools_dbsummary.php" method=POST id=main name=main>';
    echo '<table cellspacing="0" cellpadding="0"><tr><td><B>Database:</B> ';
    echo ToolsDatabaseSelect($intDatabase, true, false, true);
    echo '</td></tr></table><br><br>';
    echo '<button class="btn btn-primary" onclick="this.disabled=true;this.form.submit()">Toon structuur</button></form>';
} else {
    // Show spinner and load data via AJAX (using lib-loader component)
    echo '<lib-loader id="loading-spinner" delay="0" size="large" text="Database structuur laden..." active></lib-loader>';
    echo '<div id="db-content"></div>';
    echo '<script>
        // Uitklapper per tabel. Deze functie staat in de PAGINA en niet in het AJAX-antwoord:
        // HTML die via innerHTML binnenkomt voert zijn eigen <script> niet uit.
        window.dbsToonRecords = function(link) {
            var rij = link.closest(".db-table-head").nextElementSibling;
            if (!rij || !rij.classList.contains("db-sample-row")) { return false; }
            var cel = rij.firstElementChild;
            if (!rij.hidden) {
                rij.hidden = true;
                link.textContent = "eerste ' . DBSUMMARY_SAMPLE_ROWS . ' records";
                return false;
            }
            rij.hidden = false;
            link.textContent = "verberg records";
            if (cel.dataset.geladen) { return false; }
            cel.dataset.geladen = "1";
            cel.innerHTML = "<span class=\"cma-tool__em\">Laden&hellip;</span>";
            fetch("tools_dbsummary.php?ajax=1&Database=' . urlencode($intDatabase) . '&sample="
                    + encodeURIComponent(link.dataset.table))
                .then(function(r) { return r.text(); })
                .then(function(html) { cel.innerHTML = html; })
                .catch(function(e) {
                    // Opnieuw kunnen proberen: een mislukte poging mag niet blijven plakken.
                    cel.dataset.geladen = "";
                    cel.innerHTML = "<lib-message type=\"error\">Kon de records niet laden: " + e.message + "</lib-message>";
                });
            return false;
        };

        (function() {
            fetch("tools_dbsummary.php?ajax=1&Database=' . urlencode($intDatabase) . '")
                .then(response => response.text())
                .then(html => {
                    const loader = document.getElementById("loading-spinner");
                    if (loader && loader.hide) loader.hide();
                    document.getElementById("db-content").innerHTML = html;
                })
                .catch(error => {
                    const loader = document.getElementById("loading-spinner");
                    if (loader && loader.hide) loader.hide();
                    document.getElementById("db-content").innerHTML =
                        "<p class=\"db-fout\">Fout bij laden: " + error.message + "</p>";
                });
        })();
    </script>';
}

if (!$bJSON) {
    echo '</div></body></html>';
}
