<?php
/**
 * Migration 9.32.0: copies kept before a change move from the web root to data/.backup/bestanden.
 *
 * Writing web.config (CMA routes, the "Los op" buttons), migration 9.12.0 (app.php, _bootstrap.php, .env) and
 * ConfigLoader (data/*.json) used to put their copy next to the file. In the site root that is the web root, and a
 * copy of .env holds the secrets. File::bewaarKopie() now puts them in data/.backup/bestanden; this moves the ones
 * that are already there.
 *
 * Never overwrites: a copy whose name already exists in data/.backup/bestanden stays where it is and is reported.
 * Idempotent: a second run finds nothing to move.
 */

declare(strict_types=1);

// $siteRoot may be set beforehand by a test.
if (!isset($siteRoot)) {
    $siteRoot = defined('MIGRATION_RUNNING') ? dirname(__DIR__, 2) : dirname(__DIR__);
}

if (!is_dir($siteRoot . '/data')) {
    echo "  ⊘ Overgeslagen: data/ bestaat niet — dit lijkt geen siteroot.\n";
    return;
}

$patronen = [
    '/web.config.cma-routes-backup-*',
    '/web.config.bak-*',
    '/*.bak_retire_global',
    '/.*.bak_retire_global',
    '/data/*.json.bak',
];
$gevonden = [];
foreach ($patronen as $patroon) {
    foreach (glob($siteRoot . $patroon) ?: [] as $pad) {
        if (is_file($pad)) {
            $gevonden[$pad] = true;
        }
    }
}
if ($gevonden === []) {
    echo "  ⊘ Overgeslagen: geen kopieën in de siteroot of in data/\n";
    return;
}

$doelMap = $siteRoot . '/data/.backup/bestanden';
if (!is_dir($doelMap) && !@mkdir($doelMap, 0755, true) && !is_dir($doelMap)) {
    throw new RuntimeException('Kan data/.backup/bestanden niet aanmaken; de kopieën blijven staan waar ze staan.');
}

$verplaatst = 0;
$gebleven = [];
foreach (array_keys($gevonden) as $pad) {
    $doel = $doelMap . '/' . basename($pad);
    if (file_exists($doel)) {
        $gebleven[] = basename($pad) . ' (bestaat al in data/.backup/bestanden)';
    } elseif (@rename($pad, $doel)) {
        $verplaatst++;
    } else {
        $gebleven[] = basename($pad) . ' (verplaatsen mislukte)';
    }
}

echo "  Verplaatst: $verplaatst kopie(ën) naar data/.backup/bestanden\n";
if ($gebleven !== []) {
    echo "  LET OP: bleef staan, nakijken met de hand: " . implode(', ', $gebleven) . "\n";
}
