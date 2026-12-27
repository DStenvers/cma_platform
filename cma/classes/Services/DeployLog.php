<?php
/**
 * Het deploy-log van de site (.logs/deploy/deploy.log, geschreven door /deploy.php): de regels van de laatste run, zonder geheimen.
 *
 * Een run begint met de banner "deploy started: <tijd> <branch> (commit …)" tussen twee streepjesregels en eindigt met "deploy ended:"
 * (zie templates/deploy.php.template). Deployment forceren toont de laatste run als console; deploy_status.php geeft alleen de laatste
 * 40 regels, en daarin stond bij een mislukte run vaak alleen het einde (FAILED) en niet waarom.
 *
 * redact() is dezelfde regel als in deploy.php en deploy_status.php: het log hoort al schoon te zijn, maar een oude regel of een
 * opdracht die een token op een andere manier afdrukt mag er nooit door.
 */

declare(strict_types=1);

namespace Cma\Services;

class DeployLog
{
    /** Zoveel van het einde van het bestand wordt gelezen: een run is hooguit enkele duizenden regels. */
    public const MAX_BYTES = 1048576;

    /** Meer regels dan dit van één run worden niet getoond (de eerste vervallen; de uitkomst staat aan het eind). */
    public const MAX_REGELS = 3000;

    public static function redact(string $s): string
    {
        $out = preg_replace(
            [
                '#(://[^/@:\s]+:)[^/@\s]+@#',      // user:password@host (een token in een git-adres)
                '#github_pat_[A-Za-z0-9_]+#',      // fine-grained token
                '#gh[posru]_[A-Za-z0-9]{20,}#',    // klassiek token, OAuth, server, refresh, user-to-server
            ],
            ['$1***@', 'github_pat_***', 'gh*_***'],
            $s
        );
        return $out ?? $s;
    }

    /**
     * De regels van de laatste run (vanaf de streepjesregel boven "deploy started:"), zonder geheimen.
     *
     * @return array{gevonden: bool, regels: list<string>, ingekort: bool}
     *   gevonden: false als het bestand er niet is of geen run bevat; regels dan leeg.
     *   ingekort: true als de run langer was dan MAX_REGELS (of begon vóór het gelezen stuk); dan ontbreekt het begin.
     */
    public static function laatsteRun(string $pad): array
    {
        $leeg = ['gevonden' => false, 'regels' => [], 'ingekort' => false];
        if (!is_file($pad) || !is_readable($pad)) {
            return $leeg;
        }
        $grootte = (int) filesize($pad);
        $fh = fopen($pad, 'rb');
        if ($fh === false) {
            return $leeg;
        }
        try {
            $vanaf = max(0, $grootte - self::MAX_BYTES);
            fseek($fh, $vanaf);
            $tekst = (string) stream_get_contents($fh);
        } finally {
            fclose($fh);
        }
        $regels = preg_split('/\r\n|\n|\r/', $tekst) ?: [];
        if ($vanaf > 0) {
            array_shift($regels); // de eerste regel is waarschijnlijk half
        }
        while ($regels !== [] && trim((string) end($regels)) === '') {
            array_pop($regels);
        }
        $start = null;
        for ($i = count($regels) - 1; $i >= 0; $i--) {
            if (str_starts_with($regels[$i], 'deploy started:')) {
                $start = ($i > 0 && preg_match('/^-{20,}$/', $regels[$i - 1]) === 1) ? $i - 1 : $i;
                break;
            }
        }
        if ($start === null) {
            return $leeg;
        }
        $run = array_slice($regels, $start);
        $ingekort = false;
        if (count($run) > self::MAX_REGELS) {
            $run = array_slice($run, -self::MAX_REGELS);
            $ingekort = true;
        }
        return [
            'gevonden' => true,
            'regels' => array_map(static fn(string $r): string => self::redact($r), $run),
            'ingekort' => $ingekort,
        ];
    }
}
