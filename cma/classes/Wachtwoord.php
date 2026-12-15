<?php

declare(strict_types=1);

namespace Cma;

use App\Library\EnvFile;

/**
 * De wachtwoorden van de CMA (tblUsers.userPassword): maken en controleren, op één plek.
 *
 * Een wachtwoord wordt nooit als tekst bewaard. Eerst een HMAC-SHA256 met de sleutel CMA_WACHTWOORD_SLEUTEL uit .env (een willekeurige
 * waarde per site, aangemaakt door migratie 9.31.0), daarna password_hash(). Wie alleen de database heeft (een kopie, een back-up),
 * kan zonder die sleutel geen enkel wachtwoord uitproberen.
 *
 * Wat er in de kolom kan staan:
 *  - 'h1$' + hash: het wachtwoord precies zoals getypt (hoofdlettergevoelig);
 *  - 'k1$' + hash: omgezet uit een oud wachtwoord in platte tekst. Dat werd hoofdletterongevoelig vergeleken, dus deze hash is van de
 *    kleine letters. Na de eerstvolgende goede login wordt hij vervangen door een 'h1$'-hash van wat de gebruiker typte;
 *  - een kale password_hash() (zonder sleutel), van het oude "wachtwoord resetten": ook vervangen na een goede login;
 *  - platte tekst, zolang migratie 9.31.0 nog niet heeft gedraaid (inloggen gebeurt vóór de migraties).
 * Een leeg wachtwoord klopt nooit, ook niet bij een gebruiker zonder wachtwoord (SSO of inlogcode).
 */
final class Wachtwoord
{
    public const SLEUTEL = 'CMA_WACHTWOORD_SLEUTEL';

    private const PRECIES = 'h1$';
    private const KLEINE_LETTERS = 'k1$';

    /** De sleutel uit .env, '' als hij er (nog) niet is. */
    public static function sleutel(): string
    {
        return trim((string) EnvFile::value(self::SLEUTEL));
    }

    /** Een nieuwe sleutel: 32 willekeurige bytes als hex. */
    public static function nieuweSleutel(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** De waarde om te bewaren voor een nieuw wachtwoord. Zonder sleutel een fout: dan zou het wachtwoord nergens meer kloppen. */
    public static function maak(string $wachtwoord): string
    {
        return self::PRECIES . password_hash(self::metSleutel($wachtwoord), PASSWORD_DEFAULT);
    }

    /** De waarde om te bewaren voor een oud wachtwoord in platte tekst (migratie 9.31.0): blijft hoofdletterongevoelig tot de volgende login. */
    public static function uitPlatteTekst(string $oud): string
    {
        return self::KLEINE_LETTERS . password_hash(self::metSleutel(strtolower($oud)), PASSWORD_DEFAULT);
    }

    /** Is de opgeslagen waarde nog platte tekst (geen van de hashvormen, niet leeg)? */
    public static function isPlatteTekst(?string $opgeslagen): bool
    {
        $opgeslagen = (string) $opgeslagen;
        return $opgeslagen !== ''
            && !str_starts_with($opgeslagen, self::PRECIES)
            && !str_starts_with($opgeslagen, self::KLEINE_LETTERS)
            && password_get_info($opgeslagen)['algo'] === null;
    }

    /** Klopt het ingevoerde wachtwoord met wat er bewaard is? */
    public static function klopt(string $ingevoerd, ?string $opgeslagen): bool
    {
        $opgeslagen = (string) $opgeslagen;
        if ($ingevoerd === '' || $opgeslagen === '') {
            return false;
        }
        if (str_starts_with($opgeslagen, self::PRECIES)) {
            return password_verify(self::metSleutel($ingevoerd), substr($opgeslagen, strlen(self::PRECIES)));
        }
        if (str_starts_with($opgeslagen, self::KLEINE_LETTERS)) {
            return password_verify(self::metSleutel(strtolower($ingevoerd)), substr($opgeslagen, strlen(self::KLEINE_LETTERS)));
        }
        if (password_get_info($opgeslagen)['algo'] !== null) {
            return password_verify($ingevoerd, $opgeslagen);
        }
        return hash_equals(strtolower($opgeslagen), strtolower($ingevoerd));
    }

    /** Moet de bewaarde waarde na een goede login vervangen worden door maak()? Alleen als er een sleutel is. */
    public static function moetVernieuwd(?string $opgeslagen): bool
    {
        $opgeslagen = (string) $opgeslagen;
        if (self::sleutel() === '') {
            return false;
        }
        return !str_starts_with($opgeslagen, self::PRECIES)
            || password_needs_rehash(substr($opgeslagen, strlen(self::PRECIES)), PASSWORD_DEFAULT);
    }

    /** Een tijdelijk wachtwoord (wachtwoord resetten): 12 tekens zonder letters die op elkaar lijken (0/O, 1/l/I). */
    public static function tijdelijk(): string
    {
        $tekens = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $uit = '';
        for ($i = 0; $i < 12; $i++) {
            $uit .= $tekens[random_int(0, strlen($tekens) - 1)];
        }
        return $uit;
    }

    private static function metSleutel(string $wachtwoord): string
    {
        $sleutel = self::sleutel();
        if ($sleutel === '') {
            throw new \RuntimeException('De instelling ' . self::SLEUTEL . ' ontbreekt in .env. Draai de migraties van de CMA (9.31.0 maakt hem aan); '
                . 'zonder deze sleutel is geen wachtwoord te maken of te controleren.');
        }
        return hash_hmac('sha256', $wachtwoord, $sleutel);
    }
}
