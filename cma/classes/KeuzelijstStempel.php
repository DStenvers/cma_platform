<?php

declare(strict_types=1);

namespace Cma;

/**
 * KeuzelijstStempel — zegt de browser of zijn bewaarde keuzelijsten (cmaComboCache, localStorage) nog gelden.
 *
 * De browser bewaart de opties van keuzelijsten, zodat een volgend record of formulier ze niet opnieuw van de server hoeft
 * te halen. Een nieuwe optie moet wel meteen zichtbaar zijn. Daarom zet form.php bij elk verzoek deze stempel op .form-layout
 * (data-keuzelijst-stempel), en geldt een bewaarde lijst alleen bij dezelfde stempel. De stempel verandert:
 *  - bij elke opslag of verwijdering via de CMA, van welke gebruiker ook (FormDataProvider roept verhoog() aan);
 *  - bij "Cache legen" (het getal in .cache/cma/asset_version telt mee).
 * Wijzigingen buiten de CMA om (de site, een synchronisatie) zien browsers na de bewaartijd in cmaComboCache.
 *
 * Kosten: twee kleine bestanden lezen per form.php, één schrijven per opslag.
 */
final class KeuzelijstStempel
{
    public const BESTAND = 'keuzelijsten';

    /** Alleen voor de tests: de map met de stempel (anders .cache/cma in de siteroot). */
    private static ?string $mapOverride = null;

    public static function useMap(?string $map): void
    {
        self::$mapOverride = $map;
    }

    public static function map(): string
    {
        return self::$mapOverride ?? (dirname(__DIR__, 2) . '/.cache/cma');
    }

    /** De huidige stempel: verandert na elke opslag via de CMA en na "Cache legen". */
    public static function huidige(): string
    {
        $map = self::map();
        $wijziging = @file_get_contents($map . '/' . self::BESTAND);
        $cacheLegen = @file_get_contents($map . '/asset_version');
        return substr(md5(trim((string) $wijziging) . '|' . trim((string) $cacheLegen)), 0, 12);
    }

    /** Na een opslag of verwijdering: alle browsers halen hun keuzelijsten bij het volgende formulier opnieuw op. */
    public static function verhoog(): void
    {
        $map = self::map();
        if (!is_dir($map)) {
            @mkdir($map, 0775, true);
        }
        @file_put_contents($map . '/' . self::BESTAND, sprintf('%.6f', microtime(true)), LOCK_EX);
    }
}
