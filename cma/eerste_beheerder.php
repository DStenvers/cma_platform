<?php
/**
 * Eerste beheerder van een nieuwe site, vanaf de opdrachtregel op de server.
 *
 *   php cma/eerste_beheerder.php <inlognaam> <e-mailadres>
 *
 * Maakt een developer aan (de hoogste rol: daarna kan hij alles, ook andere gebruikers aanmaken) met dit e-mailadres en een
 * willekeurig wachtwoord dat niemand kent. Hij logt in via "Inloggegevens vergeten?" op het inlogscherm: een inlogcode per e-mail
 * (LoginCodeService), daarna stelt hij zelf een wachtwoord in. Met SSO logt hij in met een account met hetzelfde e-mailadres of
 * dezelfde inlognaam. Zo bestaat er nooit een account met een bekend wachtwoord.
 *
 * Alleen CLI: wie de server kan bedienen, mag een beheerder maken; via de webserver geeft dit een 404. Weigert een inlognaam of
 * e-mailadres dat al bestaat. Vereist de migraties (de wachtwoordsleutel van 9.31.0, de kolommen van de inlogcode van 9.28.0).
 *
 * Exitcodes: 0 = aangemaakt, 1 = niet aangemaakt (de reden staat op stderr), 2 = verkeerd aangeroepen.
 */

use App\Library\Database;
use Cma\SecurityHelper;
use Cma\Wachtwoord;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$_SERVER['REQUEST_URI'] ??= '/cma/eerste_beheerder.php';
require_once __DIR__ . '/bootstrap.inc';

$naam = trim((string) ($argv[1] ?? ''));
$email = trim((string) ($argv[2] ?? ''));
if ($naam === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || count($argv) > 3) {
    fwrite(STDERR, "Gebruik: php cma/eerste_beheerder.php <inlognaam> <e-mailadres>\n");
    exit(2);
}
if (Wachtwoord::sleutel() === '') {
    fwrite(STDERR, "De wachtwoordsleutel ontbreekt (" . Wachtwoord::SLEUTEL . "): draai eerst php cma/migrate.php\n");
    exit(1);
}

$conn = Database::getConnection('users');
$kolommen = SecurityHelper::tblUsersBestaandeKolommen($conn) ?? [];
$heeft = fn(string $kolom) => in_array(strtolower($kolom), array_map('strtolower', $kolommen), true);
foreach (['userEMail', 'login_code_hash'] as $nodig) {
    if (!$heeft($nodig)) {
        fwrite(STDERR, "tblUsers mist de kolom $nodig: draai eerst php cma/migrate.php\n");
        exit(1);
    }
}

// Past het in de kolom? Access kapt een te lange tekst stil af (userLogin is vaak 20 tekens).
$meta = $conn->query('SELECT userLogin, userEMail FROM tblUsers WHERE 1=0');
foreach ([0 => $naam, 1 => $email] as $i => $waarde) {
    $max = (int) ($meta->getColumnMeta($i)['len'] ?? 0);
    if ($max > 0 && mb_strlen($waarde) > $max) {
        fwrite(STDERR, ($i === 0 ? 'De inlognaam' : 'Het e-mailadres') . " is te lang: hooguit $max tekens.\n");
        exit(2);
    }
}

$bestaat = Database::fetchOne('SELECT ID FROM tblUsers WHERE LCASE(userLogin) = ? OR LCASE(userEMail) = ?', [strtolower($naam), strtolower($email)], $conn);
if ($bestaat) {
    fwrite(STDERR, "Er is al een gebruiker met deze inlognaam of dit e-mailadres.\n");
    exit(1);
}

$velden = ['userLogin' => $naam, 'userFullName' => $naam, 'userEMail' => $email, 'userPassword' => Wachtwoord::maak(bin2hex(random_bytes(24)))];
if ($heeft('userLevel')) {
    $velden['userLevel'] = SecurityHelper::LEVEL_DEVELOPER;
} elseif ($heeft('userAdministrator')) {
    $velden['userAdministrator'] = true;
}
if ($heeft('userGUID')) {
    $velden['userGUID'] = \App\Library\Str::guid();
}
Database::executeOn('users', 'INSERT INTO tblUsers (' . implode(', ', array_keys($velden)) . ') VALUES (' . implode(', ', array_fill(0, count($velden), '?')) . ')', array_values($velden));

echo "Gebruiker $naam aangemaakt als developer.\n";
echo "Inloggen: op /cma/login.php via \"Inloggegevens vergeten?\" met $email (een inlogcode per e-mail), daarna een wachtwoord instellen.\n";
exit(0);
