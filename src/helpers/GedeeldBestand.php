<?php

declare(strict_types=1);

namespace App\Library;

/**
 * GedeeldBestand — een bestand lezen dat andere requests tegelijk beschrijven met LOCK_EX (de logbestanden, de schrijfstempel van een
 * Access-bestand, de historie van de geplande taken).
 *
 * Op Windows is LOCK_EX een harde vergrendeling van het hele bestand: zolang een ander request een regel toevoegt, mislukt elke lezing
 * ("fgets(): Read of 8192 bytes failed with errno=13 Permission denied"). PHP zet de stream dan op het einde, dus een lus met fgets()
 * stopte stil halverwege, en file_get_contents() gaf false. Hier wordt gelezen onder een gedeelde vergrendeling (LOCK_SH): die wacht tot
 * de schrijver klaar is, en een schrijver wacht op zijn beurt even op de lezer. De lezer houdt hem telkens maar één blok vast, nooit
 * terwijl de aanroeper de regels verwerkt, zodat een lange lezing (een logbestand van een drukke dag) de requests niet ophoudt.
 *
 * Op Linux is flock() advies: daar werkt het net zo, alleen hield niets de lezer daar ooit tegen.
 */
final class GedeeldBestand
{
    /** Zoveel bytes per keer onder de gedeelde vergrendeling. */
    private const BLOK = 262144;

    /**
     * De hele inhoud, of false als het bestand er niet is of niet te openen is (zoals file_get_contents()).
     */
    public static function lees(string $pad): string|false
    {
        if (!is_file($pad)) {
            return false;
        }
        $handle = @fopen($pad, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $vergrendeld = flock($handle, LOCK_SH);
            $inhoud = stream_get_contents($handle);
            if ($vergrendeld) {
                flock($handle, LOCK_UN);
            }
            return $inhoud;
        } finally {
            fclose($handle);
        }
    }

    /**
     * De regels één voor één, elk met zijn regeleinde (zoals fgets()). Met $vanaf > 0 begint hij op die positie en slaat hij de eerste,
     * aangesneden regel over. Een bestand dat er niet is, geeft niets; een bestand dat er is maar niet te openen, een fout.
     *
     * @return \Generator<int,string>
     */
    public static function regels(string $pad, int $vanaf = 0): \Generator
    {
        if (!is_file($pad)) {
            return;
        }
        $handle = @fopen($pad, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Het bestand ' . basename($pad) . ' is niet te openen.');
        }
        try {
            $positie = max(0, $vanaf);
            $rest = '';
            $overslaan = $positie > 0;
            while (true) {
                $vergrendeld = flock($handle, LOCK_SH);
                fseek($handle, $positie);
                $blok = fread($handle, self::BLOK);
                if ($vergrendeld) {
                    flock($handle, LOCK_UN);
                }
                if ($blok === false || $blok === '') {
                    break;
                }
                $positie += strlen($blok);
                $rest .= $blok;
                $begin = 0;
                while (($einde = strpos($rest, "\n", $begin)) !== false) {
                    $regel = substr($rest, $begin, $einde - $begin + 1);
                    $begin = $einde + 1;
                    if ($overslaan) {
                        $overslaan = false;
                        continue;
                    }
                    yield $regel;
                }
                $rest = (string) substr($rest, $begin);
            }
            // De laatste regel zonder regeleinde: onder de vergrendeling gelezen, dus geen regel die nog geschreven wordt.
            if ($rest !== '' && !$overslaan) {
                yield $rest;
            }
        } finally {
            fclose($handle);
        }
    }
}
