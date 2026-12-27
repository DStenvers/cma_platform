<?php
/**
 * Geplande taken — de weergave die het scherm (tools_cron.php) en de details van een taak (tools_cron_taak.php) delen: een moment, een
 * duur en de uitkomst van een run.
 */

declare(strict_types=1);

use App\Library\Date;
use App\Library\Server;
use Cma\Cron\Task;

/** "12 november 2026 06:00", of "vandaag 06:00" (midden in een zin met een kleine letter); '' zonder moment. */
function cma_cron_moment(?int $ts, bool $inZin = false): string
{
    if (!$ts) {
        return '';
    }
    $tekst = Date::longDate($ts) . ' ' . date('H:i', $ts);
    return $inZin ? mb_strtolower($tekst) : $tekst;
}

/** "45 s", "2 min", "2 min 5 s". */
function cma_cron_duur(int $seconden): string
{
    return $seconden < 60 ? $seconden . ' s' : intdiv($seconden, 60) . ' min' . ($seconden % 60 ? ' ' . ($seconden % 60) . ' s' : '');
}

/** De uitkomst van een run als label: OK, Waarschuwing of Fout. */
function cma_cron_uitkomst(string $status): string
{
    [$type, $tekst] = match ($status) {
        Task::OK => ['success', 'OK'],
        Task::WARNING => ['warning', 'Waarschuwing'],
        default => ['error', 'Fout'],
    };
    return '<lib-label type="' . $type . '">' . Server::htmlEncode($tekst) . '</lib-label>';
}
