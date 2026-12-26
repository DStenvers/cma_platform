<?php

declare(strict_types=1);

namespace App\Library;

/**
 * OPcache verversen zonder herstart.
 *
 * opcache_reset() plant alleen een herstart, en zolang die wacht staat OPcache uit: elk verzoek compileert dan alle PHP opnieuw. De
 * herstart gebeurt pas als geen enkel php-proces nog een verzoek afhandelt; op een server met verkeer (of met een proces dat vastzit)
 * kan dat uren duren, en dan helpt alleen een herstart van IIS. Gecompileerde code hangt alleen af van het bestand, dus wat niet meer
 * klopt is precies wat op schijf veranderd is: ververs() maakt die scripts één voor één ongeldig (opcache_invalidate()). Dat werkt
 * meteen, voor alle processen (ze delen het geheugen van OPcache), en OPcache blijft aan.
 */
final class Opcache
{
    /**
     * De gecachte scripts waarvan het bestand een andere wijzigingstijd heeft dan bij het compileren. Zonder tijd in de status
     * (opcache.validate_timestamps uit) telt elk script. Een bestand dat weg is, telt niet: dat wordt niet meer geladen, en
     * opcache_invalidate() kan het niet meer vinden.
     *
     * @param array<string, array{full_path?: string, timestamp?: int}> $scripts de 'scripts' van opcache_get_status(true)
     * @return list<string>
     */
    public static function verouderd(array $scripts): array
    {
        $uit = [];
        foreach ($scripts as $pad => $script) {
            $pad = (string) ($script['full_path'] ?? $pad);
            clearstatcache(true, $pad);
            $tijd = @filemtime($pad);
            if ($tijd === false) {
                continue;
            }
            if (!isset($script['timestamp']) || (int) $script['timestamp'] !== $tijd) {
                $uit[] = $pad;
            }
        }
        return $uit;
    }

    /**
     * Elk script dat op schijf veranderd is ongeldig maken; het volgende verzoek compileert het opnieuw.
     *
     * @return array{aan: bool, scripts: int, ververst: int, mislukt: int, reden: string}
     *   aan: OPcache draait in dit proces; scripts: het aantal gecachte scripts; reden: waarom er niets kon (leeg als het lukte)
     */
    public static function ververs(): array
    {
        $uitkomst = ['aan' => false, 'scripts' => 0, 'ververst' => 0, 'mislukt' => 0, 'reden' => ''];
        if (!function_exists('opcache_get_status') || !function_exists('opcache_invalidate')) {
            $uitkomst['reden'] = 'OPcache is niet geladen';
            return $uitkomst;
        }
        $status = @opcache_get_status(true);
        if (!is_array($status)) {
            $uitkomst['reden'] = 'OPcache staat uit, of opcache.restrict_api laat dit pad niet toe';
            return $uitkomst;
        }
        if (empty($status['opcache_enabled'])) {
            $uitkomst['reden'] = !empty($status['restart_pending'])
                ? 'OPcache staat uit tot een geplande herstart doorgaat (opcache_reset() of een vol geheugen); een herstart van IIS helpt'
                : 'OPcache staat uit';
            return $uitkomst;
        }
        $scripts = is_array($status['scripts'] ?? null) ? $status['scripts'] : [];
        $uitkomst['aan'] = true;
        $uitkomst['scripts'] = count($scripts);
        foreach (self::verouderd($scripts) as $pad) {
            if (@opcache_invalidate($pad, true)) {
                $uitkomst['ververst']++;
            } else {
                $uitkomst['mislukt']++;
            }
        }
        return $uitkomst;
    }

    /** Hoe vaak OPcache op acceptatie en productie kijkt of een bestand veranderd is, als de instelling automatisch is. */
    public const CONTROLE_SERVER = 60;

    /**
     * Hoe vaak OPcache kijkt of een bestand veranderd is (opcache.revalidate_freq, seconden), voor de rest van dit verzoek. Elke
     * controle is een stat() per geladen bestand, onder Windows ongeveer 20 µs: bij 100 tot 450 bestanden per verzoek 2 tot 9 ms.
     * De instelling opcache_revalidate_freq; automatisch (-1) is dat CONTROLE_SERVER op acceptatie en productie, en elders de waarde
     * van php.ini: een ontwikkelmachine staat vaak op test (T), en daar moet een bewerkt bestand meteen gelden. Een deploy (deploy.php) en Cache
     * leegmaken verversen de gewijzigde scripts zelf (ververs()), dus op een server mag de controle zelden. Kan tijdens het verzoek
     * (PHP_INI_ALL) en geldt voor de bestanden die daarna geladen worden. Zonder OPcache doet dit niets.
     */
    public static function stelControleIn(string $omgeving): void
    {
        if (!function_exists('opcache_get_status')) {
            return;
        }
        $seconden = (int) Settings::get('opcache_revalidate_freq', -1);
        if ($seconden < 0) {
            if (!in_array(strtoupper($omgeving), ['A', 'P'], true)) {
                return;
            }
            $seconden = self::CONTROLE_SERVER;
        }
        @ini_set('opcache.revalidate_freq', (string) $seconden);
    }
}
