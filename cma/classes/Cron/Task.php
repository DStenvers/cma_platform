<?php
/**
 * Een geplande taak van cma/cron.php: de taak beschrijft zichzelf, de planner (Scheduler) doet de rest.
 *
 * Een site zet elke taak als eigen klasse in één map (instelling cron_tasks_dir, standaard src/admin/tasks): bestand StbSyncTask.php met
 * `final class StbSyncTask extends \Cma\Cron\Task`; de naam eindigt op Task. Het script van de taak mag in dezelfde map staan.
 * De taak zegt wat hij is (key, name, description), wanneer hij loopt (schedule, in cron-notatie), wat er draait (command: een
 * PHP-script vanaf de root van de site, met argumenten), hoe lang hij hoogstens mag duren en hoe lang zijn logs blijven. Het script draait in een eigen PHP-proces; result() vertaalt de exitcode en de uitvoer naar ok,
 * waarschuwing of fout. Zie de CMA-documentatie, onderwerp Geplande taken.
 */

declare(strict_types=1);

namespace Cma\Cron;

abstract class Task
{
    public const OK = 'ok';
    public const WARNING = 'waarschuwing';
    public const ERROR = 'fout';

    /** Unieke sleutel: kleine letters, cijfers en _ (de map van de logs: .logs/cron/<key>/). */
    abstract public function key(): string;

    /** De naam in het scherm Geplande taken. */
    abstract public function name(): string;

    /** Eén zin: wat de taak doet. */
    abstract public function description(): string;

    /** Wanneer, in cron-notatie: minuut uur dag maand weekdag ("0 6 * * *" = elke dag om 6:00). Zie CronExpression. */
    abstract public function schedule(): string;

    /**
     * Wat er draait: het PHP-script (pad vanaf de root van de site) en daarna zijn argumenten, elk als eigen element.
     *
     * @return non-empty-list<string>
     */
    abstract public function command(): array;

    /** Hoogstens zo veel seconden; daarna wordt het proces gestopt en is de run een fout. */
    public function maxRuntime(): int
    {
        return 3600;
    }

    /** Zo veel dagen blijven de logs en de historie van deze taak bewaard; de laatste 10 runs blijven altijd. */
    public function logRetentionDays(): int
    {
        return 30;
    }

    /** Staat de taak aan op deze omgeving (O, L, T, A of P) zolang niemand hem in het scherm aan- of uitzette? */
    public function enabledOn(string $environment): bool
    {
        return true;
    }

    /**
     * De uitkomst van een run. Standaard: exitcode 0 is ok, anders fout; de samenvatting is de eerste regel van de uitvoer.
     *
     * @return array{status: string, summary: string}
     */
    public function result(int $exitCode, string $output): array
    {
        $regels = self::lines($output);
        return [
            'status' => $exitCode === 0 ? self::OK : self::ERROR,
            'summary' => $regels[0] ?? ($exitCode === 0 ? 'Klaar, zonder uitvoer' : 'Gestopt met exitcode ' . $exitCode),
        ];
    }

    /**
     * De niet-lege regels van de uitvoer, zonder witruimte eromheen.
     *
     * @return list<string>
     */
    final public static function lines(string $output): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: []), static fn(string $r): bool => $r !== ''));
    }
}
