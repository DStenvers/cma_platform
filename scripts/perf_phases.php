<?php
/**
 * perf_phases.php — waar gaat de tijd van een request heen? Rekent de "phase"-regels van de performancelog uit.
 *
 * Gebruik (vanuit de siteroot):  php vendor/stenversonline/platform/scripts/perf_phases.php [JJJJ-MM-DD] [min-aantal]
 * Per pagina/actie: aantal, mediaan en p90 van het totaal, de mediaan per fase (startup, bootstrap, login, migrations, handler) en van de
 * database (verbinden, queries). Met een drempel (PERF_LOG_MIN_MS, standaard 200 ms) staan alleen de trage requests in de log. De fasen lopen na elkaar; "db" en "rechten" vallen binnen die fasen.
 */
$root = getcwd();
$dag = $argv[1] ?? date('Y-m-d');
$min = (int) ($argv[2] ?? 5);
$file = "$root/.logs/perf/perf_$dag.log";
if (!is_file($file)) {
    fwrite(STDERR, "Geen log: $file\n");
    exit(1);
}
$rows = [];
foreach (file($file, FILE_IGNORE_NEW_LINES) as $l) {
    $e = json_decode($l, true);
    if (is_array($e) && ($e['type'] ?? '') === 'phase') {
        $rows[$e['name']][] = $e;
    }
}
$med = static function (array $v): float { sort($v); return $v ? (float) $v[intdiv(count($v) - 1, 2)] : 0.0; };
if ($rows) {
    $kortste = min(array_map(static fn($r) => min(array_map(static fn($x) => (float) $x['ms'], $r)), $rows));
    printf("Kortste request in de log: %.0f ms. Met een drempel (PERF_LOG_MIN_MS) gaan aantallen en medianen alleen over de trage requests.\n", $kortste);
}
uasort($rows, static fn($a, $b) => count($b) <=> count($a));
printf("%-34s %5s %7s %7s | %6s %6s %6s %6s %7s | %6s %6s %4s\n", 'pagina/actie', 'n', 'tot med', 'tot p90', 'start', 'boot', 'login', 'migr', 'handler', 'connect', 'query', '#q');
foreach ($rows as $name => $r) {
    if (count($r) < $min) {
        continue;
    }
    $tot = array_map(static fn($x) => (float) $x['ms'], $r);
    sort($tot);
    $f = static fn(string $k) => $med(array_map(static fn($x) => (float) ($x['ctx']['phases'][$k] ?? 0), $r));
    printf("%-34s %5d %7.0f %7.0f | %6.0f %6.0f %6.0f %6.0f %7.0f | %6.0f %6.0f %4.0f\n", substr($name, 0, 34), count($r), $med($tot), $tot[min(count($tot) - 1, (int) (count($tot) * 0.9))],
        $f('startup'), $f('bootstrap'), $f('login'), $f('migrations'), $f('handler'),
        $med(array_map(static fn($x) => (float) ($x['ctx']['db']['connect_ms'] ?? 0), $r)),
        $med(array_map(static fn($x) => (float) ($x['ctx']['db']['query_ms'] ?? 0), $r)),
        $med(array_map(static fn($x) => (float) ($x['ctx']['db']['queries'] ?? 0), $r)));
}
