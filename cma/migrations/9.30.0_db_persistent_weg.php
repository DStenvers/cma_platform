<?php

declare(strict_types=1);
/**
 * Migration 9.30.0: de instelling DB_PERSISTENT weghalen uit de .env-bestanden van de site.
 *
 * Of een databaseverbinding persistent is, bepaalt Database::usePersistentConnection() zelf: altijd, behalve een Access-bestand vlak
 * na een schrijfactie (DB_PERSISTENT_WRITE_PAUSE) en tijdens onderhoud. Een overgebleven DB_PERSISTENT doet niets meer; deze migratie
 * haalt de regel weg zodat niemand denkt dat hij nog iets regelt. Alleen die regel: DB_PERSISTENT_WRITE_PAUSE en alles daaromheen
 * blijven staan. Idempotent.
 */

use App\Library\DatabaseRelease;
use App\Library\EnvFile;

$root = DatabaseRelease::root();
$aangepast = [];
foreach (['.env', '.env.local', '.env.development', '.env.test', '.env.acceptance', '.env.production'] as $naam) {
    $pad = $root . '/' . $naam;
    if (!is_file($pad)) {
        continue;
    }
    $oud = (string) file_get_contents($pad);
    $nieuw = EnvFile::withoutKey($oud, 'DB_PERSISTENT');
    if ($nieuw === $oud) {
        continue;
    }
    if (file_put_contents($pad, $nieuw) === false) {
        return ['success' => false, 'error' => "Kan $naam niet schrijven"];
    }
    $aangepast[] = $naam;
}
return ['success' => true, 'message' => $aangepast === [] ? 'DB_PERSISTENT stond in geen enkel .env-bestand' : 'DB_PERSISTENT weggehaald uit ' . implode(', ', $aangepast)];
