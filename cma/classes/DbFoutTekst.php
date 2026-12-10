<?php

declare(strict_types=1);

namespace Cma;

/**
 * Databasefouten die een eindgebruiker kan krijgen, in gewone taal. De Access-driver geeft ze in de taal van het
 * besturingssysteem ("-3701 You must enter a value in the 'tblUsers.userPassword' field." / "Voer een waarde in voor
 * het veld tblUsers.userPassword."); dat is voor een gebruiker niet te lezen.
 */
final class DbFoutTekst
{
    /** Vriendelijke tekst voor een bekende databasefout; een andere melding blijft ongewijzigd. */
    public static function vriendelijk(string $melding): string
    {
        // Verplicht veld leeg (Access -3701), Engelse en Nederlandse driver
        if (preg_match("/You must enter a value in the '?(\\w+(?:\\.\\w+)?)'? field/i", $melding, $m)
            || preg_match('/Voer een waarde in voor het veld \'?(\w+(?:\.\w+)?)\'?/iu', $melding, $m)) {
            return "Het veld '" . $m[1] . "' is verplicht";
        }
        return $melding;
    }

    /** Past vriendelijk() toe op het 'error'-veld van een API-antwoord, ook in de rijen van 'results'. */
    public static function antwoord(array $data): array
    {
        if (isset($data['error']) && is_string($data['error'])) {
            $data['error'] = self::vriendelijk($data['error']);
        }
        if (isset($data['results']) && is_array($data['results'])) {
            foreach ($data['results'] as $i => $rij) {
                if (is_array($rij) && isset($rij['error']) && is_string($rij['error'])) {
                    $data['results'][$i]['error'] = self::vriendelijk($rij['error']);
                }
            }
        }
        return $data;
    }
}
