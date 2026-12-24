<?php

declare(strict_types=1);

/**
 * Router voor ReportExporterTest (php -S): voert één ReportExporter-download uit zoals een echte pagina dat doet, zodat de test de
 * statuscode, de koppen en de body ziet. De opdracht komt base64(JSON) in ?a=: {fn, data, headers, filename, title, pending, db, sql, format}.
 */

$root = dirname(__DIR__, 3);
require getenv('CMA_TEST_AUTOLOAD') ?: $root . '/vendor/autoload.php';   // LocalHttpServer geeft cma_test_autoload() door
require $root . '/cma/autoload.php';

use Cma\QueryBuilder;
use Cma\ReportExporter;

$a = json_decode((string) base64_decode((string) ($_GET['a'] ?? ''), true), true) ?: [];
$fn = (string) ($a['fn'] ?? '');

if (!empty($a['pending'])) {
    // de pagina had al uitvoer (de CMA-schil) voordat hij wist dat er een download kwam
    ob_start();
    echo 'SCHIL-UITVOER';
    ob_start();
    echo 'NOG-EEN-BUFFER';
}

$data = $a['data'] ?? [];
$headers = $a['headers'] ?? [];
$filename = $a['filename'] ?? 'rapport';

switch ($fn) {
    case 'downloadCSV':
        ReportExporter::downloadCSV($data, $headers, $filename);
        break;
    case 'downloadExcel':
        ReportExporter::downloadExcel($data, $headers, $filename);
        break;
    case 'downloadJSON':
        ReportExporter::downloadJSON($data, $headers, $filename);
        break;
    case 'downloadHTML':
        ReportExporter::downloadHTML($data, $headers, $filename, (string) ($a['title'] ?? ''));
        break;
    case 'exportFromBuilder':
        $pdo = new PDO('sqlite:' . $a['db']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $builder = new QueryBuilder(['mode' => 'sql', 'rawSql' => (string) $a['sql']], $pdo);
        ReportExporter::exportFromBuilder($builder, (string) $a['format'], $filename, (string) ($a['title'] ?? ''));
        break;
}
echo 'NA-DE-DOWNLOAD';   // moet nooit verschijnen: een download eindigt met exit
