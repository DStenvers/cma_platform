<?php
/**
 * lint.php — `php -l` over alle PHP-bestanden van het platform (src, cma, library), zonder vendor en node_modules.
 * Gebruik: composer lint   (of: php scripts/lint.php)
 * Exitcode 1 als een bestand een syntaxisfout heeft.
 */
$root = dirname(__DIR__);
$skip = '#[\\\\/](vendor|node_modules|\.git|\.cache|cypress)[\\\\/]#';
$fouten = 0;
$aantal = 0;
foreach (['src', 'cma', 'library'] as $map) {
    if (!is_dir("$root/$map")) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$map", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $pad = $f->getPathname();
        if (!preg_match('/\.(php|inc)$/i', $pad) || preg_match($skip, $pad)) {
            continue;
        }
        $aantal++;
        $uit = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($pad) . ' 2>&1', $uit, $code);
        if ($code !== 0) {
            $fouten++;
            echo implode("\n", $uit), "\n";
        }
    }
}
echo "$aantal bestanden gecontroleerd, $fouten met een syntaxisfout.\n";
exit($fouten > 0 ? 1 : 0);
