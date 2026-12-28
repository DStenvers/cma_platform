<?php
/**
 * Welke logbronnen bestaan er op deze site?
 *
 * Losgetrokken van logreader.php zodat de keuze te testen is zonder bootstrap,
 * inlog en een draaiende site: het is pure logica over bestandsnamen, en juist
 * daar zaten de randgevallen (een bron met datumrotatie, een leeg pad, de bron
 * die op dat moment bekeken wordt).
 */

/**
 * Bestaat deze logbron?
 *
 * Een ontbrekend bestand is hier geen fout maar een normale toestand: de
 * cache-log verschijnt pas als er iets gecachet is, en de log voor
 * ongeautoriseerde toegang op een site waar dat nooit gebeurt helemaal nooit.
 *
 * @param string        $key        Sleutel van de bron ('perf', 'unauthorized', …).
 * @param array         $bron       De brondefinitie uit logreader.php.
 * @param array         $datumLogs  Per bron met datumrotatie de gevonden datums. Zo'n
 *                                  bron telt als aanwezig zodra er één bestand van is —
 *                                  `path` wijst namelijk naar de gekozen datum, en dat
 *                                  die dag leeg was zegt niets over de bron.
 * @param callable|null $tabelCheck Beantwoordt of de tabel achter een database-bron
 *                                  bestaat. Ontbreekt hij, dan blijft zo'n bron staan:
 *                                  niet kunnen controleren is geen reden om een
 *                                  werkende keuze weg te halen.
 */
function cma_logreader_bron_bestaat(string $key, array $bron, array $datumLogs, ?callable $tabelCheck = null): bool
{
    if (array_key_exists($key, $datumLogs)) {
        return !empty($datumLogs[$key]);
    }

    if (!empty($bron['isDatabase'])) {
        return $tabelCheck === null ? true : (bool) $tabelCheck($key, $bron);
    }

    // Een leeg pad is geen pad: ini_get('error_log') levert een lege string op
    // als er geen PHP-log is ingesteld.
    $pad = (string) ($bron['path'] ?? '');
    return $pad !== '' && is_file($pad);
}

/**
 * De bronnen die getoond mogen worden, in de volgorde waarin ze gedefinieerd zijn.
 *
 * De gekozen bron blijft er altijd bij staan, ook als het bestand er niet (meer)
 * is — anders wijst de keuzelijst iets anders aan dan wat eronder getoond wordt,
 * bijvoorbeeld vlak nadat je een log geleegd en verwijderd hebt.
 *
 * @return array Dezelfde vorm als $bronnen, alleen minder rijen.
 */
function cma_logreader_beschikbare_bronnen(array $bronnen, string $selectedLog, array $datumLogs, ?callable $tabelCheck = null): array
{
    $beschikbaar = [];
    foreach ($bronnen as $key => $bron) {
        if ((string) $key === $selectedLog
            || cma_logreader_bron_bestaat((string) $key, $bron, $datumLogs, $tabelCheck)) {
            $beschikbaar[$key] = $bron;
        }
    }
    return $beschikbaar;
}

/**
 * De laatste $aantal niet-lege regels van een logbestand, oudste eerst. Leest hoogstens $maxBytes van het einde van het bestand.
 *
 * Met $filter blijven alleen de regels over waarin die tekst voorkomt (hoofdletterongevoelig), gekozen uit het hele gelezen stuk en
 * niet alleen uit de laatste regels: zoeken moet ook iets vinden dat een paar honderd regels terug staat.
 *
 * Vroeger las de logreader vanaf het BEGIN van dat stuk en stopte na drie keer het aantal gevraagde regels; een log met meer regels
 * (het deploy-log met de composer-uitvoer is zo'n log) toonde daardoor oude regels in plaats van de nieuwste.
 *
 * @return list<string>
 */
function LogreaderLaatsteRegels(string $pad, int $aantal, string $filter = '', int $maxBytes = 2097152): array
{
    $grootte = @filesize($pad);
    if ($grootte === false || $grootte === 0 || $aantal < 1) {
        return [];
    }
    // GedeeldBestand: er wordt tegelijk in geschreven (LOCK_EX); met fgets() stopte de lezing op Windows dan halverwege. Vanaf een
    // positie slaat hij de aangesneden eerste regel over.
    $regels = [];
    foreach (\App\Library\GedeeldBestand::regels($pad, max(0, $grootte - $maxBytes)) as $regel) {
        if (trim($regel) === '' || ($filter !== '' && stripos($regel, $filter) === false)) {
            continue;
        }
        $regels[] = $regel;
        if (count($regels) > $aantal * 2) {
            $regels = array_slice($regels, -$aantal); // houd het geheugen klein: alleen de staart telt
        }
    }
    return count($regels) > $aantal ? array_slice($regels, -$aantal) : $regels;
}

/** Soorten met een bestand per dag en een datumkeuze: submap en voorvoegsel zijn de sleutel (perf/perf_2026-01-31.log). */
const CMA_LOGREADER_PER_DAG = ['perf', 'debug', '404'];

/**
 * De sleutel van een geplande taak in een bron taak_<sleutel> (de logs van cma/cron.php: cron/<sleutel>/<sleutel>_<datum>.log), of null.
 * De sleutel komt uit ?log= en wordt een pad: alleen kleine letters, cijfers en _.
 */
function cma_logreader_taak(string $log): ?string
{
    return preg_match('/^taak_([a-z0-9_]+)$/', $log, $m) === 1 ? $m[1] : null;
}

/** Heeft deze soort een bestand per dag (en dus een datumkeuze en leegmaken per dag)? */
function cma_logreader_per_dag(string $log): bool
{
    return in_array($log, CMA_LOGREADER_PER_DAG, true) || cma_logreader_taak($log) !== null;
}

/**
 * De logbestanden van één soort die er nu zijn. Met $datum alleen die dag (bij een soort per dag), zonder alle dagen. De PHP-log
 * heeft ook een bestand per dag (php_errors_<datum>.log): daar horen alle dagen bij, naast het ingestelde bestand zelf. Een geplande
 * taak (taak_<sleutel>) heeft zijn logs in cron/<sleutel>/.
 *
 * @param string $phpLog ini_get('error_log')
 * @return list<string>
 */
function cma_logreader_bestanden(string $log, string $logsBase, string $phpLog = '', ?string $datum = null): array
{
    $dag = $datum ?? '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]';
    $taak = cma_logreader_taak($log);
    if ($taak !== null) {
        $bestanden = (glob($logsBase . '/cron/' . $taak . '/' . $taak . '_' . $dag . '.log') ?: []);
    } elseif (in_array($log, CMA_LOGREADER_PER_DAG, true)) {
        $bestanden = (glob($logsBase . '/' . $log . '/' . $log . '_' . $dag . '.log') ?: []);
    } else {
        $bestanden = match ($log) {
            'php' => $phpLog === '' ? [] : array_merge([$phpLog], (glob(dirname($phpLog) . '/php_errors_[0-9]*.log') ?: [])),
            'cache' => [$logsBase . '/cache/cache.log'],
            'deploy' => [$logsBase . '/deploy/deploy.log'],
            'unauthorized' => [$logsBase . '/access/unauthorized_access.log'],
            default => [],
        };
    }
    $gezien = [];
    foreach (array_filter($bestanden, static fn($b): bool => is_string($b) && is_file($b)) as $b) {
        $gezien[(string) (realpath($b) ?: $b)] = $b;
    }
    return array_values($gezien);
}

/**
 * Logbestanden leegmaken. Een bestand met een datum in de naam verdwijnt, de andere blijven leeg staan (daar schrijft de site in door).
 * Lukt verwijderen niet omdat het bestand in gebruik is, dan is het in elk geval leeg. De @: een waarschuwing in de uitvoer zou de
 * redirect erna tegenhouden; wat niet lukte staat in de uitkomst.
 *
 * @param list<string> $bestanden
 * @return array{gelukt: int, mislukt: list<string>}
 */
function cma_logreader_leegmaken(array $bestanden): array
{
    $mislukt = [];
    foreach ($bestanden as $b) {
        $weg = preg_match('/_\d{4}-\d{2}-\d{2}\.log$/', $b) && @unlink($b);
        if (!$weg && @file_put_contents($b, '') === false) {
            $mislukt[] = basename($b);
        }
    }
    return ['gelukt' => count($bestanden) - count($mislukt), 'mislukt' => $mislukt];
}
