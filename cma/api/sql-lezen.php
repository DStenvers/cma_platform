<?php
/**
 * Alleen-lezen SQL met een sleutel, zonder CMA-login. POST database=<naam> en query=<SELECT>, header X-Sql-Sleutel.
 * Met POST snelheid=<JJJJ-MM-DD> (leeg: vandaag) in plaats van een query: de samenvatting van de fase-timing van die dag
 * (PerformanceLogger: per pagina, per pagina en rol, de traagste requests en de duurste query's, zonder waarden en zonder url's).
 * Voorwaarden en configuratie: Cma\Services\SqlLeesApi. Alles wat niet mag binnenkomen krijgt een kale 404.
 */
declare(strict_types=1);

define('CMA_EIGEN_AUTHENTICATIE', true);
require_once __DIR__ . '/../bootstrap.inc';

use App\Library\Database;
use Cma\CmaRepository;
use Cma\ConfigLoader;
use Cma\Services\SqlLeesApi;

while (ob_get_level() > 0) {
    ob_end_clean();
}
$antwoord = static function (int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$siteRoot = dirname(__DIR__, 2);
$bestand = $siteRoot . '/data/sql-lees-api.json';
$config = is_file($bestand) ? json_decode((string) file_get_contents($bestand), true) : null;
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !SqlLeesApi::magBinnen(is_array($config) ? $config : null, (string) ($_cmaEnv ?? ''), (string) ($_SERVER['HTTP_X_SQL_SLEUTEL'] ?? ''), date('Y-m-d'), SqlLeesApi::veiligeVerbinding($_SERVER))) {
    $antwoord(404, ['error' => 'niet gevonden']);
}

if (isset($_POST['snelheid'])) {
    $dag = trim((string) $_POST['snelheid']) ?: date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dag)) {
        $antwoord(400, ['error' => 'snelheid: een datum als JJJJ-MM-DD']);
    }
    $dagen = [];
    foreach (glob($siteRoot . '/.logs/perf/perf_*.log') ?: [] as $f) {
        if (preg_match('/perf_(\d{4}-\d{2}-\d{2})\.log$/', $f, $m)) {
            $dagen[] = $m[1];
        }
    }
    sort($dagen);
    @file_put_contents($siteRoot . '/.logs/sql-lezen_' . date('Y-m-d') . '.log',
        json_encode(['ts' => date('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'database' => 'snelheid', 'query' => $dag, 'uitkomst' => 'samenvatting']) . "\n", FILE_APPEND | LOCK_EX);
    $antwoord(200, [
        'datum' => $dag,
        'ingeschakeld' => \Cma\Services\PerformanceLogger::phasesEnabled(),
        'dagen' => $dagen,
        'per_pagina' => \Cma\Services\PerformanceLogger::phaseSummary($dag),
        'per_rol' => \Cma\Services\PerformanceLogger::phaseSummary($dag, true),
        'traagst' => \Cma\Services\PerformanceLogger::phaseSlowest($dag, 25),
        'queries' => \Cma\Services\PerformanceLogger::phaseQueries($dag, 25),
        'cache' => \Cma\Services\PerformanceLogger::phaseCache($dag),
    ]);
}

$naam = (string) ($_POST['database'] ?? 'data');
$sql = trim(rtrim(trim((string) ($_POST['query'] ?? '')), ';'));
$database = SqlLeesApi::magDatabase($config, $naam) ? ConfigLoader::getDatabase($naam) : null;
if ($database === null) {
    $antwoord(400, ['error' => 'database niet toegestaan']);
}
$weigering = SqlLeesApi::weigering($sql);
$log = static function (string $uitkomst) use ($siteRoot, $naam, $sql): void {
    if (!is_dir($siteRoot . '/.logs')) {
        @mkdir($siteRoot . '/.logs', 0755, true);
    }
    @file_put_contents($siteRoot . '/.logs/sql-lezen_' . date('Y-m-d') . '.log',
        json_encode(['ts' => date('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'database' => $naam, 'query' => $sql, 'uitkomst' => $uitkomst], JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
};
if ($weigering !== '') {
    $log('geweigerd: ' . $weigering);
    $antwoord(400, ['error' => $weigering]);
}

try {
    $conn = CmaRepository::openConnectionById((int) $database['id']);
    if ($conn === null) {
        throw new \RuntimeException('geen verbinding');
    }
    $type = Database::getDatabaseType($conn);
    $conn->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $transactie = $type === 'postgresql' || $type === 'postgres' || $type === 'pgsql';
    if ($transactie) {
        $conn->beginTransaction();
        foreach (SqlLeesApi::postgresVooraf() as $opdracht) {
            $conn->exec($opdracht);
        }
    }
    $stmt = $conn->prepare($type === 'access' ? Database::encodeForOdbc($sql) : ($transactie ? SqlLeesApi::postgresBegrensd($sql) : $sql));
    $stmt->execute();
    $rijen = [];
    $meer = false;
    while (($rij = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
        if (count($rijen) >= SqlLeesApi::MAX_RIJEN) {
            $meer = true;
            break;
        }
        $rijen[] = SqlLeesApi::maskeer($rij);
    }
    $stmt->closeCursor();
    if ($transactie) {
        $conn->rollBack();
    }
    $log(count($rijen) . ' rijen');
    $antwoord(200, ['rijen' => $rijen, 'meer' => $meer]);
} catch (\Throwable $e) {
    $log('fout');
    $melding = preg_replace('/(host|server at|user)\s*=?\s*"?[^"\s,;]+"?( \([^)]*\))?/i', '$1 (verborgen)', Database::cleanErrorMessage($e->getMessage()));
    $antwoord(500, ['error' => $melding]);
}
