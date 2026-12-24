<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Hoe sterk een wachtwoord is: weak, medium, strong of very-strong. De server-kant van lib-password-strength
 * (library/webcomponents/lib-password-strength.js): dezelfde regels, want een POST kan buiten het scherm om komen.
 * cma/tests/fixtures/wachtwoordsterkte.json houdt beide gelijk (WachtwoordSterkteTest en lib-password-strength.test.js).
 *
 * Het minimum is de instelling password_min_strength (standaard medium), voor de CMA en de front-end van een site. Alleen bij het
 * kiezen van een nieuw wachtwoord; een bestaand wachtwoord blijft werken.
 */
final class WachtwoordSterkte
{
    public const NIVEAUS = ['weak', 'medium', 'strong', 'very-strong'];
    public const LABELS = ['weak' => 'Zwak', 'medium' => 'Matig', 'strong' => 'Sterk', 'very-strong' => 'Zeer sterk'];

    /** Woorden die iedereen als eerste probeert; met cijfers of tekens ervoor of erachter blijft het zwak (Wachtwoord1!). */
    private const BEKEND = ['password', 'wachtwoord', 'welkom', 'welcome', 'qwerty', 'qwertyuiop', 'azerty', 'asdfgh', 'asdfghjkl', 'zxcvbn',
        'geheim', 'secret', 'letmein', 'admin', 'administrator', 'beheerder', 'iloveyou', 'monkey', 'dragon', 'sunshine', 'football',
        'voetbal', 'hallo', 'hello', 'test', 'changeme', 'default', 'gebruiker', 'user', 'login', 'inloggen', 'master', 'abc'];

    /** De sterkte van dit wachtwoord. */
    public static function niveau(string $wachtwoord): string
    {
        $n = mb_strlen($wachtwoord, 'UTF-8');
        $kern = (string) preg_replace('/^[^\p{L}]+|[^\p{L}]+$/u', '', mb_strtolower($wachtwoord, 'UTF-8'));
        if ($n < 8 || self::eenvoudigPatroon($wachtwoord) || in_array($kern, self::BEKEND, true)) {
            return 'weak';
        }
        $k = 0;
        foreach (['/\p{Ll}/u', '/\p{Lu}/u', '/\p{Nd}/u', '/[^\p{L}\p{Nd}]/u'] as $soort) {
            if (preg_match($soort, $wachtwoord)) {
                $k++;
            }
        }
        if (($n >= 16 && $k >= 3) || $n >= 20 || ($n >= 12 && $k === 4)) {
            return 'very-strong';
        }
        if (($n >= 10 && $k >= 3) || ($n >= 14 && $k >= 2) || $n >= 16) {
            return 'strong';
        }
        if ($k >= 2 || $n >= 12) {
            return 'medium';
        }
        return 'weak';
    }

    /** Het ingestelde minimum (password_min_strength), of het gegeven minimum; een onbekende waarde telt als medium. */
    public static function minimum(?string $min = null): string
    {
        $min = $min ?? (string) Settings::get('password_min_strength');
        return in_array($min, self::NIVEAUS, true) ? $min : 'medium';
    }

    /** Haalt dit wachtwoord het minimum? */
    public static function haalt(string $wachtwoord, ?string $min = null): bool
    {
        return array_search(self::niveau($wachtwoord), self::NIVEAUS, true) >= array_search(self::minimum($min), self::NIVEAUS, true);
    }

    /** De melding voor een wachtwoord dat het minimum niet haalt. */
    public static function melding(?string $min = null): string
    {
        return 'Dit wachtwoord is te zwak: minimaal ' . mb_strtolower(self::LABELS[self::minimum($min)], 'UTF-8')
            . '. Maak het langer, of gebruik ook hoofdletters, cijfers of leestekens.';
    }

    /** Alle tekens gelijk, of een reeks die steeds één opschuift (12345678, abcdefgh, 87654321). */
    private static function eenvoudigPatroon(string $wachtwoord): bool
    {
        $t = preg_split('//u', mb_strtolower($wachtwoord, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($t) < 2) {
            return true;
        }
        if (count(array_unique($t)) === 1) {
            return true;
        }
        $stap = mb_ord($t[1], 'UTF-8') - mb_ord($t[0], 'UTF-8');
        if (abs($stap) !== 1) {
            return false;
        }
        for ($i = 2, $m = count($t); $i < $m; $i++) {
            if (mb_ord($t[$i], 'UTF-8') - mb_ord($t[$i - 1], 'UTF-8') !== $stap) {
                return false;
            }
        }
        return true;
    }
}
