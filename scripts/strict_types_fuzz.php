<?php
/**
 * Vergelijkingsharnas voor strict_types: roept elke publieke statische methode van de opgegeven klassen aan met lastige invoer (null, int, float,
 * bool, numerieke strings, arrays) en schrijft per aanroep de uitkomst (hash van de returnwaarde of de klasse van de exception) als JSON.
 *
 * Gebruik: draai het twee keer, op de boom VOOR en NA het toevoegen van declare(strict_types=1), en vergelijk de twee JSON-uitvoeren. Een aanroep die
 * eerst 'ok:' gaf en nu 'ex:TypeError' is een nieuwe fout: dit script is zelf niet strict, dus het bootst een niet-strikte aanroeper (de rest van de
 * code) na die een int, null of float in een functie geeft waarvan het bestand nu strikt is.
 *
 *   php scripts/strict_types_fuzz.php <siteroot> 'App\Library\SQL' 'App\Library\Str' > voor.json   (en dan op de andere boom > na.json)
 */
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE); ini_set('display_errors', '0');
$root = $argv[1];
$tmp = sys_get_temp_dir() . '/strictfuzz_' . getmypid(); @mkdir($tmp); chdir($tmp);   // schrijfacties van de geteste klassen landen in een wegwerpmap
require $root . '/vendor/autoload.php';
if (is_file($root . '/cma/autoload.php')) { require $root . '/cma/autoload.php'; }
@set_error_handler(fn() => true);
$samples = [null, '', 'abc', "it's \"x\"", '12', '-3', '1.5', 'true', '2026-11-29', '[naam]', 0, 1, -1, 7, 1.5, 0.0, true, false, [], ['a' => 1, 'b' => '2'], [1, 2, 3], ['x', 'y']];
$out = [];
foreach (array_slice($argv, 2) as $cls) {
    if (!class_exists($cls)) { fwrite(STDERR, "bestaat niet: $cls\n"); continue; }
    $rc = new ReflectionClass($cls);
    foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if (!$m->isStatic() || $m->getDeclaringClass()->getName() !== $cls || $m->isAbstract()) continue;
        $name = $m->getName();
        if (preg_match('/^(clear|delete|remove|write|save|send|redirect|reset|release|recycle|put|flush|touch|unlink|mail|exit|die|log|debug|start|stop|upload)/i', $name)) continue;
        $n = $m->getNumberOfParameters(); $req = $m->getNumberOfRequiredParameters();
        for ($arity = max($req, min(1, $n)); $arity <= min($n, 3); $arity++) {
            // alle samples voor arg 1; voor extra args een kleine set
            $extra = [[], [null], ['x'], [1], ['abc', 'def'], [[], null], ['a', 1]];
            foreach ($samples as $si => $s) {
                foreach ($arity === 1 ? [[]] : array_slice($extra, 0, 5) as $ei => $e) {
                    $args = array_merge([$s], array_slice($e, 0, $arity - 1));
                    while (count($args) < $arity) $args[] = null;
                    $key = "$cls::$name/$arity/s$si/e$ei";
                    try { ob_start(); $r = $m->invokeArgs(null, $args); ob_end_clean(); $out[$key] = 'ok:' . md5(var_export($r, true)); }
                    catch (Throwable $t) { @ob_end_clean(); $out[$key] = 'ex:' . get_class($t); }
                }
            }
        }
    }
}
echo "\n@@JSON@@" . json_encode($out) . "\n";   // met een markering: sommige klassen schrijven zelf naar stdout
