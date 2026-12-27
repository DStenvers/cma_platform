<?php
/**
 * Het foutenoverzicht van een dag mailen (App\Library\ErrorDigest): één mail met de PHP-foutlog en de JavaScript-fouten van die dag,
 * per melding geteld, naar ERROR_MAIL_TO met ERROR_MAIL_BCC in bcc. Alleen via de opdrachtregel; een site zet het als geplande taak
 * (Cma\Cron\Task, command ['cma/foutenoverzicht.php']) op 23:59, met ERROR_MAIL_BUNDEL aan, zodat er geen mail per fout meer gaat.
 *
 *   php cma/foutenoverzicht.php                    het overzicht van vandaag
 *   php cma/foutenoverzicht.php --dag=2026-12-27   van die dag
 *   php cma/foutenoverzicht.php --opnieuw          ook als die dag al verstuurd is
 *
 * Exitcodes: 0 = verstuurd of al verstuurd, 2 = niet verstuurd omdat het uit staat (Systeeminstellingen), 1 = mislukt.
 */

declare(strict_types=1);

use App\Library\ErrorDigest;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SERVER['REQUEST_URI'] ??= '/cma/foutenoverzicht.php';
require_once __DIR__ . '/bootstrap.inc';

$dag = date('Y-m-d');
$opnieuw = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--dag=(\d{4}-\d{2}-\d{2})$/', $arg, $m) === 1) {
        $dag = $m[1];
    } elseif ($arg === '--opnieuw') {
        $opnieuw = true;
    } else {
        fwrite(STDERR, "Onbekend argument: $arg (gebruik --dag=JJJJ-MM-DD en --opnieuw)\n");
        exit(1);
    }
}

$uitkomst = ErrorDigest::verstuur($dag, $opnieuw);
echo $uitkomst['tekst'] . "\n";
exit(match ($uitkomst['status']) {
    'verstuurd', 'al_verstuurd' => 0,
    'uit' => 2,
    default => 1,
});
