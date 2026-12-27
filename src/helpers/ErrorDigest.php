<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Het foutenoverzicht van één dag: één mail in plaats van een mail per fout.
 *
 * Met ERROR_MAIL_BUNDEL (Systeeminstellingen, Fouten één keer per dag mailen) mailen ErrorHandler en Error geen losse fouten meer;
 * cma/foutenoverzicht.php (de geplande taak van de site, om 23:59) mailt dan van die dag één overzicht naar ERROR_MAIL_TO, met
 * ERROR_MAIL_BCC in bcc: de regels uit de PHP-foutlog (.logs/phperrors/php_errors_<dag>.log) en de JavaScript-fouten uit
 * tblCMAJavascriptErrors, elk gegroepeerd per melding (cijfers tellen niet mee: "docentID=12" en "docentID=4328" is dezelfde regel), met
 * het aantal en de eerste en laatste keer. Fouten bovenaan, dan waarschuwingen, meldingen en de eigen logregels van de site.
 *
 * Een merkbestand (foutenoverzicht_<dag>.sent naast de foutlog) claimt de dag vóór het versturen (atomair, fopen 'x'): een ingehaalde
 * run en het vangnet sturen hem dan niet nog eens. Lukt het versturen niet, dan gaat het merk weg en probeert de volgende het opnieuw.
 * Vangnet: tikt de klok van de geplande taken niet, dan stuurt de eerste aanvraag na middernacht het overzicht van gisteren
 * (maybeSendYesterday(), vanuit Bootstrap, na de pagina), zodat bundelen nooit betekent dat er geen foutmail meer komt.
 */
final class ErrorDigest
{
    public const FOUT = 'fout';
    public const WAARSCHUWING = 'waarschuwing';
    public const MELDING = 'melding';
    public const LOGREGEL = 'logregel';

    /** Zoveel verschillende meldingen per soort staan in de mail; de rest wordt alleen geteld. */
    public const MAX_PER_SOORT = 40;

    /** Ook de bundel is uit als de foutmail zelf uit staat of er geen ontvanger is. */
    public static function bundelActief(): bool
    {
        return (bool) Settings::get('error_mail_bundel');
    }

    /** De soort van een regel uit de foutlog (zonder tijdstempel). */
    public static function soort(string $melding): string
    {
        if (preg_match('/^PHP (Fatal|Parse)|Fatal error|Uncaught|\[SQL ERROR\]|^\[FOUTMELDING\]|^[A-Za-z\\\\_]*(Exception|Error)\b[^:]*:/', $melding) === 1) {
            return self::FOUT;
        }
        if (preg_match('/^PHP (2|32|128|512)\b|^PHP Warning/', $melding) === 1) {
            return self::WAARSCHUWING;
        }
        if (preg_match('/^PHP (8|1024|2048|8192|16384)\b|^PHP (Notice|Deprecated)/', $melding) === 1) {
            return self::MELDING;
        }
        return self::LOGREGEL;
    }

    /** De sleutel waarop gegroepeerd wordt: zonder cijferreeksen en dubbele spaties. */
    public static function sleutel(string $melding): string
    {
        return (string) preg_replace(['/\d+/', '/\s+/'], ['#', ' '], trim($melding));
    }

    /**
     * Groepeer de regels van één dag uit de PHP-foutlog. Puur, zodat het te testen is. Een regel die niet met een tijdstempel begint (een
     * stack trace) hoort bij de melding erboven en telt niet apart.
     *
     * @param  iterable<string> $regels
     * @return array{totaal: int, groepen: list<array{soort: string, melding: string, aantal: int, eerste: string, laatste: string}>}
     */
    public static function vatPhpSamen(iterable $regels): array
    {
        $groepen = [];
        $totaal = 0;
        foreach ($regels as $regel) {
            $regel = (string) $regel;
            if (preg_match('/^\[(\d{1,2}-[A-Za-z]{3}-\d{4} (\d{2}:\d{2}:\d{2})[^\]]*|\d{4}-\d{2}-\d{2} (\d{2}:\d{2}:\d{2}))\] (.+)$/', $regel, $m) !== 1) {
                continue;
            }
            $tijd = $m[2] !== '' ? $m[2] : $m[3];
            $melding = mb_scrub(trim($m[4]), 'UTF-8');
            $totaal++;
            $sleutel = self::sleutel($melding);
            if (!isset($groepen[$sleutel])) {
                $groepen[$sleutel] = ['soort' => self::soort($melding), 'melding' => $melding, 'aantal' => 0, 'eerste' => $tijd, 'laatste' => $tijd];
            }
            $groepen[$sleutel]['aantal']++;
            $groepen[$sleutel]['laatste'] = $tijd;
        }
        return ['totaal' => $totaal, 'groepen' => self::sorteer(array_values($groepen))];
    }

    /**
     * Groepeer de JavaScript-fouten van één dag (rijen uit tblCMAJavascriptErrors). Puur.
     *
     * @param  iterable<array<string, mixed>> $rijen met error_message, page_url en datestamp
     * @return array{totaal: int, groepen: list<array{melding: string, pagina: string, aantal: int, eerste: string, laatste: string}>}
     */
    public static function vatJsSamen(iterable $rijen): array
    {
        $groepen = [];
        $totaal = 0;
        foreach ($rijen as $rij) {
            $melding = mb_scrub(trim((string) ($rij['error_message'] ?? '')), 'UTF-8');
            if ($melding === '') {
                $melding = '(geen melding)';
            }
            $tijd = ($t = strtotime((string) ($rij['datestamp'] ?? ''))) !== false ? date('H:i:s', $t) : '';
            $totaal++;
            $sleutel = self::sleutel($melding);
            if (!isset($groepen[$sleutel])) {
                $groepen[$sleutel] = ['melding' => $melding, 'pagina' => (string) ($rij['page_url'] ?? ''), 'aantal' => 0, 'eerste' => $tijd, 'laatste' => $tijd];
            }
            $groepen[$sleutel]['aantal']++;
            if ($tijd !== '' && ($groepen[$sleutel]['eerste'] === '' || $tijd < $groepen[$sleutel]['eerste'])) {
                $groepen[$sleutel]['eerste'] = $tijd;
            }
            if ($tijd > $groepen[$sleutel]['laatste']) {
                $groepen[$sleutel]['laatste'] = $tijd;
            }
        }
        $lijst = array_values($groepen);
        usort($lijst, static fn(array $a, array $b): int => $b['aantal'] <=> $a['aantal']);
        return ['totaal' => $totaal, 'groepen' => $lijst];
    }

    /** Fouten eerst, dan waarschuwingen, meldingen en logregels; binnen een soort het vaakst bovenaan. */
    private static function sorteer(array $groepen): array
    {
        $volgorde = [self::FOUT => 0, self::WAARSCHUWING => 1, self::MELDING => 2, self::LOGREGEL => 3];
        usort($groepen, static fn(array $a, array $b): int => [$volgorde[$a['soort']], $b['aantal']] <=> [$volgorde[$b['soort']], $a['aantal']]);
        return $groepen;
    }

    /** "27 december 2026": de dag in woorden. */
    public static function dagInWoorden(string $dag): string
    {
        $t = strtotime($dag);
        return $t === false ? $dag : (int) date('j', $t) . ' ' . mb_strtolower(Date::longMonth((int) date('n', $t))) . ' ' . date('Y', $t);
    }

    /**
     * De mail: onderwerp en HTML.
     *
     * @param array{totaal: int, groepen: list<array<string, mixed>>} $php
     * @param array{totaal: int, groepen: list<array<string, mixed>>} $js
     * @return array{onderwerp: string, html: string}
     */
    public static function maakMail(string $dag, string $server, array $php, array $js): array
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tel = [];
        foreach ($php['groepen'] as $g) {
            $tel[$g['soort']] = ($tel[$g['soort']] ?? 0) + $g['aantal'];
        }
        $fouten = ($tel[self::FOUT] ?? 0) + $js['totaal'];
        $woorden = self::dagInWoorden($dag);
        $onderwerp = 'Foutenoverzicht ' . $server . ' van ' . $woorden . ': '
            . ($fouten === 1 ? '1 fout' : $fouten . ' fouten')
            . (($anders = $php['totaal'] + $js['totaal'] - $fouten) > 0 ? ', ' . $anders . ($anders === 1 ? ' andere melding' : ' andere meldingen') : '');

        $html = '<p>De fouten en meldingen op ' . $e($server) . ' op ' . $e($woorden) . ', per melding geteld. Alles staat ook in de CMA onder '
              . '<i>Logbestanden lezen</i>.</p>';
        if ($php['totaal'] + $js['totaal'] === 0) {
            return ['onderwerp' => $onderwerp, 'html' => $html . '<p>Geen fouten of meldingen.</p>'];
        }
        $kop = static fn(string $t): string => '<h3 style="margin:18px 0 6px">' . $t . '</h3>';
        $tabel = static function (array $groepen, bool $metPagina) use ($e): string {
            $h = '<table cellpadding="4" cellspacing="0" border="0" style="border-collapse:collapse">'
               . '<tr><td style="color:#666">Aantal</td><td style="color:#666">Tijd</td><td style="color:#666">Melding</td></tr>';
            $getoond = 0;
            $rest = 0;
            $restAantal = 0;
            foreach ($groepen as $g) {
                if ($getoond >= self::MAX_PER_SOORT) {
                    $rest++;
                    $restAantal += $g['aantal'];
                    continue;
                }
                $getoond++;
                $tijd = $g['eerste'] === $g['laatste'] ? $g['eerste'] : $g['eerste'] . ' tot ' . $g['laatste'];
                $h .= '<tr style="border-top:1px solid #eee"><td style="text-align:right;vertical-align:top">' . $g['aantal'] . '</td>'
                    . '<td style="white-space:nowrap;vertical-align:top;color:#666">' . $e($tijd) . '</td>'
                    . '<td style="vertical-align:top;font-family:Consolas,monospace;font-size:12px">' . $e(mb_strimwidth($g['melding'], 0, 400, '…'))
                    . ($metPagina && $g['pagina'] !== '' ? '<br><span style="color:#666">' . $e($g['pagina']) . '</span>' : '') . '</td></tr>';
            }
            $h .= '</table>';
            if ($rest > 0) {
                $h .= '<p style="color:#666">En nog ' . $rest . ' andere meldingen (' . $restAantal . ' keer).</p>';
            }
            return $h;
        };
        $namen = [self::FOUT => 'Fouten', self::WAARSCHUWING => 'Waarschuwingen', self::MELDING => 'Meldingen (verouderd, notice)', self::LOGREGEL => 'Logregels van de site'];
        foreach ($namen as $soort => $naam) {
            $groepen = array_values(array_filter($php['groepen'], static fn(array $g): bool => $g['soort'] === $soort));
            if ($groepen !== []) {
                $html .= $kop($naam . ' (' . ($tel[$soort] ?? 0) . ')') . $tabel($groepen, false);
            }
        }
        if ($js['groepen'] !== []) {
            $html .= $kop('JavaScript-fouten in de browser (' . $js['totaal'] . ')') . $tabel($js['groepen'], true);
        }
        return ['onderwerp' => $onderwerp, 'html' => $html];
    }

    /**
     * Het vangnet: is het overzicht van gisteren niet verstuurd, verstuur het dan na deze aanvraag. Goedkoop als er niets te doen is:
     * twee instellingen en één bestand.
     */
    public static function maybeSendYesterday(): void
    {
        try {
            if (PHP_SAPI === 'cli' || !self::bundelActief() || !EnvFile::flag('ERROR_MAIL_ENABLED')) {
                return;
            }
            $dag = date('Y-m-d', (int) strtotime('yesterday'));
            $log = self::phpLog($dag);
            if ($log === null || is_file(dirname($log) . '/foutenoverzicht_' . $dag . '.sent')) {
                return;
            }
            register_shutdown_function(static function () use ($dag): void {
                try {
                    self::verstuur($dag);
                } catch (\Throwable $e) {
                    error_log('Foutenoverzicht van ' . $dag . ' niet verstuurd: ' . $e->getMessage());
                }
            });
        } catch (\Throwable $e) {
            // Het vangnet mag een pagina nooit laten vallen.
        }
    }

    /** De foutlog van $dag, naast de foutlog van vandaag (ErrorHandler::getErrorLogFile()). */
    public static function phpLog(string $dag): ?string
    {
        $vandaag = ErrorHandler::getErrorLogFile();
        if ($vandaag === null || $vandaag === '') {
            return null;
        }
        $pad = (string) preg_replace('/_\d{4}-\d{2}-\d{2}\.log$/', '_' . $dag . '.log', $vandaag);
        return $pad !== $vandaag || $dag === date('Y-m-d') ? $pad : null;
    }

    /**
     * Verstuur het overzicht van $dag (Y-m-d), als dat nog niet gebeurd is.
     *
     * @return array{status: string, tekst: string} status: verstuurd, al_verstuurd, uit (bundel of foutmail uit, geen ontvanger) of mislukt
     */
    public static function verstuur(string $dag, bool $opnieuw = false): array
    {
        if (!self::bundelActief() || !EnvFile::flag('ERROR_MAIL_ENABLED')) {
            return ['status' => 'uit', 'tekst' => 'Niet verstuurd: Fouten mailen of Fouten één keer per dag mailen staat uit (Systeeminstellingen).'];
        }
        $aan = trim((string) Settings::get('error_mail_to'));
        if ($aan === '') {
            return ['status' => 'uit', 'tekst' => 'Niet verstuurd: er is geen ontvanger (Ontvanger foutmeldingen, Systeeminstellingen).'];
        }
        $log = self::phpLog($dag);
        $merk = $log !== null ? dirname($log) . '/foutenoverzicht_' . $dag . '.sent' : null;
        if ($merk !== null) {
            if ($opnieuw && is_file($merk)) {
                @unlink($merk);
            }
            // De dag claimen vóór het versturen: wie het merk niet kan aanmaken, is te laat (al verstuurd, of een ander is bezig).
            $fh = @fopen($merk, 'x');
            if ($fh === false) {
                return ['status' => 'al_verstuurd', 'tekst' => 'Het overzicht van ' . self::dagInWoorden($dag) . ' is al verstuurd.'];
            }
            fclose($fh);
        }
        $vrijgeven = static function () use ($merk): void {
            if ($merk !== null) {
                @unlink($merk);
            }
        };

        $php = self::vatPhpSamen($log !== null && is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : []);
        $jsRijen = [];
        $jsFout = '';
        try {
            $jsRijen = Database::fetchAll(
                'SELECT error_message, page_url, datestamp FROM tblCMAJavascriptErrors WHERE datestamp >= ' . SQL::postDateOnly($dag)
                . ' AND datestamp < ' . SQL::postDateOnly(date('Y-m-d', (int) strtotime($dag . ' +1 day'))),
                [],
                Database::getConnection('data')
            );
        } catch (\Throwable $e) {
            $jsFout = $e->getMessage();
        }
        $js = self::vatJsSamen($jsRijen);
        // Op de opdrachtregel is er geen SERVER_NAME: dan de naam van de map van de site (op de server heet die naar het adres).
        $server = (string) ($_SERVER['SERVER_NAME'] ?? '');
        if ($server === '') {
            $server = $log !== null ? basename(dirname($log, 3)) : php_uname('n');
        }
        $mail = self::maakMail($dag, $server, $php, $js);
        if ($jsFout !== '') {
            $mail['html'] .= '<p style="color:#a00">De JavaScript-fouten waren niet te lezen: ' . htmlspecialchars($jsFout, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }

        try {
            $m = new Email();
            $m->setSubject($mail['onderwerp']);
            $m->setBody($mail['html']);
            foreach (array_filter(array_map('trim', explode(',', $aan))) as $ontvanger) {
                $m->addRecipient($ontvanger);
            }
            $bcc = trim((string) Settings::get('error_mail_bcc'));
            if ($bcc !== '') {
                $m->addRecipientsBCC($bcc);
            }
            if (!$m->send()) {
                $vrijgeven();
                return ['status' => 'mislukt', 'tekst' => 'De mail is niet verstuurd (zie de e-maillog).'];
            }
        } catch (\Throwable $e) {
            $vrijgeven();
            return ['status' => 'mislukt', 'tekst' => 'De mail is niet verstuurd: ' . $e->getMessage()];
        }
        return ['status' => 'verstuurd', 'tekst' => $mail['onderwerp']];
    }
}
