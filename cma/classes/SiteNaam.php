<?php
declare(strict_types=1);

namespace Cma;

use App\Library\Application;

/**
 * Is deze site de genoemde klant? Vergelijkt met appname, company en org van de site, als tekst: zonder opmaak
 * (appname kan HTML bevatten, bv. 'mijn <font class=green>&bull;</font> RINO'), zonder spaties en zonder hoofdletters.
 * Zo is "mijn•RINO" gelijk aan 'mijn <font>&bull;</font> RINO' en "RINO Amsterdam" aan 'RINO amsterdam'.
 *
 * Gebruikt voor klantspecifiek gedrag dat in de ASP-CMA aan de sitenaam hing: de literatuur-plugin (mijn•RINO) en
 * geen groepering in keuzelijsten (RINO Amsterdam).
 */
final class SiteNaam
{
    /** De naam als vergelijkbare tekst: zonder tags, entiteiten, witruimte en hoofdletters. */
    public static function normaliseer(string $naam): string
    {
        $tekst = html_entity_decode(strip_tags($naam), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strtolower((string) preg_replace('/\s+/u', '', $tekst), 'UTF-8');
    }

    /** True als appname, company of org van deze site (als tekst) gelijk is aan $naam. */
    public static function is(string $naam): bool
    {
        $doel = self::normaliseer($naam);
        if ($doel === '') {
            return false;
        }
        foreach (['appname', 'company', 'org'] as $sleutel) {
            if (self::normaliseer((string) Application::get($sleutel, '')) === $doel) {
                return true;
            }
        }
        return false;
    }
}
