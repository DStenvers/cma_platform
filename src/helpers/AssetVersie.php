<?php

declare(strict_types=1);

namespace App\Library;

/**
 * De versie (?v=) voor platformbestanden die JavaScript zelf laadt: lib-toaster en lib-dialog (library.js), de afhankelijkheden van
 * lib-table, een webcomponent die pas nodig is als hij op de pagina staat. Een script- of link-tag in de pagina heeft zijn eigen
 * ?v= (de wijzigingstijd van dat bestand); een bestand dat JS later laadt, had er geen, en bleef daardoor tot een jaar in de
 * browsercache staan (web.config: max-age van een jaar), ook na een nieuwe platformversie.
 *
 * De versie is de commit van het geïnstalleerde platform (Composer\InstalledVersions): die verandert precies wanneer een
 * platformbestand verandert, en kost niets (installed.php staat al in opcache). Zonder Composer-gegevens: de wijzigingstijd van
 * library/library.js van het pakket. De pagina krijgt hem als window.libAssetVersie (script()); lib_AssetUrl() in library.js zet hem achter een pad.
 */
final class AssetVersie
{
    private static ?string $memo = null;

    /** De versie van het platform, kort (10 tekens), of '' als er niets bekend is. */
    public static function platform(): string
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $versie = '';
        if (class_exists(\Composer\InstalledVersions::class)) {
            try {
                $ref = \Composer\InstalledVersions::getReference('stenversonline/platform');
                if (is_string($ref) && $ref !== '') {
                    $versie = substr($ref, 0, 10);
                }
            } catch (\Throwable $e) {
                $versie = '';   // pakket niet geïnstalleerd (de platformrepo zelf): hieronder de terugval
            }
        }
        if ($versie === '') {
            // library.js van het pakket zelf (src/helpers -> pakketmap): in vendor/ en in de platformrepo, waar het platform het
            // hoofdpakket is en Composer geen commit kent.
            $mtime = @filemtime(dirname(__DIR__, 2) . '/library/library.js');
            $versie = $mtime ? (string) $mtime : '';
        }
        return self::$memo = $versie;
    }

    /** Het inline script dat de versie aan de pagina geeft: window.libAssetVersie (leeg: niets). */
    public static function script(): string
    {
        $versie = self::platform();
        return $versie === '' ? '' : '<script>window.libAssetVersie=' . json_encode($versie) . ';</script>';
    }

    /** Alleen voor de tests. */
    public static function forget(): void
    {
        self::$memo = null;
    }
}
