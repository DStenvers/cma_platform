<?php

declare(strict_types=1);
/**
 * Migration 9.31.0: de wachtwoorden van de CMA (tblUsers.userPassword) als hash (Cma\Wachtwoord), niet meer als tekst.
 *
 * 1. CMA_WACHTWOORD_SLEUTEL in .env: een willekeurige waarde voor deze site, alleen als hij er nog niet staat. Een bestaande sleutel
 *    blijft altijd staan: met een andere sleutel klopt geen enkel wachtwoord meer.
 * 2. tblUsers.userPassword breed genoeg voor een hash (Access: TEXT(255); een hash is ruim 60 tekens).
 * 3. Elk wachtwoord dat nog tekst is, wordt een hash (Wachtwoord::uitPlatteTekst). Die blijft hoofdletterongevoelig, zoals het
 *    wachtwoord tot nu toe was; bij de volgende goede login wordt het een hash van precies wat er getypt is.
 * Idempotent: een tweede keer vindt hij de sleutel en geen tekst meer.
 */

use App\Library\Database;
use App\Library\DatabaseRelease;
use App\Library\EnvFile;
use Cma\Wachtwoord;

$meldingen = [];

if (Wachtwoord::sleutel() === '') {
    $pad = DatabaseRelease::root() . '/' . ($GLOBALS['_env_file'] ?? '.env');
    $inhoud = is_file($pad) ? (string) file_get_contents($pad) : '';
    $sleutel = trim((string) (EnvFile::parse($inhoud)[Wachtwoord::SLEUTEL] ?? ''));
    if ($sleutel === '') {
        $sleutel = Wachtwoord::nieuweSleutel();
        if (file_put_contents($pad, EnvFile::withKey($inhoud, Wachtwoord::SLEUTEL, $sleutel)) === false) {
            return ['success' => false, 'error' => 'Kan ' . basename($pad) . ' niet schrijven; de wachtwoorden zijn niet omgezet.'];
        }
        $meldingen[] = Wachtwoord::SLEUTEL . ' aangemaakt in ' . basename($pad);
    }
    // Voor de rest van deze run (de bootstrap las .env al vóór de migratie).
    $_ENV[Wachtwoord::SLEUTEL] = $sleutel;
    putenv(Wachtwoord::SLEUTEL . '=' . $sleutel);
}

$conn = Database::getConnection('users');
if (!$conn) {
    return ['success' => false, 'error' => 'Kan geen verbinding maken met de users-database'];
}

if ($conn->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'odbc') {
    $lengte = (int) ($conn->query('SELECT userPassword FROM tblUsers WHERE 1=0')->getColumnMeta(0)['len'] ?? 0);
    if ($lengte > 0 && $lengte < 100) {
        Database::executeDdl($conn, 'ALTER TABLE tblUsers ALTER COLUMN userPassword TEXT(255)');
        $meldingen[] = "userPassword van $lengte naar 255 tekens";
    }
}

$omgezet = 0;
foreach (Database::fetchAll('SELECT ID, userPassword FROM tblUsers', [], $conn) as $rij) {
    if (Wachtwoord::isPlatteTekst($rij['userPassword'] ?? null)) {
        $omgezet += Database::executeOn('users', 'UPDATE tblUsers SET userPassword = ? WHERE ID = ?',
            [Wachtwoord::uitPlatteTekst((string) $rij['userPassword']), (int) $rij['ID']]);
    }
}
$meldingen[] = $omgezet === 0 ? 'geen wachtwoorden in tekst meer' : "$omgezet wachtwoord(en) omgezet naar een hash";

return ['success' => true, 'message' => implode('; ', $meldingen)];
