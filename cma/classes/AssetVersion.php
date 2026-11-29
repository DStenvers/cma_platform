<?php

declare(strict_types=1);

namespace Cma;

/**
 * AssetVersion — de versie (?v=…) achter de CMA-bundels, afgeleid van de bestanden zelf.
 *
 * Vroeger stond hier een vaste tekst die iemand moest ophogen bij elke JS/CSS-wijziging; wie dat vergat, serveerde oude bestanden uit de
 * browsercache. Nu is de versie een hash van pad, wijzigingstijd en grootte van alle bundelbestanden (JS, formulier-JS en CSS), plus het
 * "Cache legen"-getal uit .cache/cma/asset_version. Een gewijzigd of vervangen bestand (deploy, composer update) geeft vanzelf een andere
 * versie; een onveranderde set blijft gelijk, dus de browsercache blijft werken.
 *
 * Kosten: één stat() per bundelbestand (ruim zestig); die uitkomst staat AssetVersion::TTL seconden in APCu (per site), zonder APCu
 * eenmaal per request in het geheugen.
 */
final class AssetVersion
{
    /** Hoe lang de berekende versie in APCu blijft staan (seconden). Een bewerkte JS in ontwikkeling is dus binnen 30 s zichtbaar. */
    public const TTL = 30;

    private static ?string $memo = null;

    /**
     * Hash van de bestanden: pad, mtime en grootte van elk, in volgorde. Ontbrekende bestanden tellen als "afwezig" (ook dat is een verandering).
     *
     * @param string[] $files absolute paden
     */
    public static function compute(array $files, string $salt = ''): string
    {
        $parts = [$salt];
        foreach ($files as $f) {
            $f = (string) $f;
            clearstatcache(true, $f);
            $parts[] = $f . ':' . (is_file($f) ? (int) @filemtime($f) . ':' . (int) @filesize($f) : 'afwezig');
        }
        return substr(md5(implode('|', $parts)), 0, 10);
    }

    /**
     * De versie voor deze site.
     *
     * @param string[] $files absolute paden van alle bundelbestanden
     * @param string   $siteKey onderscheidt sites die APCu delen (de map van de CMA)
     * @param string   $bump    het "Cache legen"-getal (leeg als er geen is)
     */
    public static function current(array $files, string $siteKey, string $bump = ''): string
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $key = 'cma_asset_ver:' . md5($siteKey . '|' . $bump);
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $hit = apcu_fetch($key, $ok);
            if ($ok && is_string($hit) && $hit !== '') {
                return self::$memo = $hit;
            }
        }
        $version = self::compute($files, $bump);
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_store($key, $version, self::TTL);
        }
        return self::$memo = $version;
    }

    /** Alleen voor de tests: het geheugen van dit request wissen. */
    public static function forget(): void
    {
        self::$memo = null;
    }
}
