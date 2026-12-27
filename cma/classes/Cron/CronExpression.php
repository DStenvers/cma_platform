<?php
/**
 * Een planning in cron-notatie: vijf velden, minuut uur dag maand weekdag ("0 6 * * *" = elke dag om 6:00).
 *
 * Per veld: `*`, een getal, een reeks (`1-5`), een stap (`*\/15`, `8-18/2`) en lijsten daarvan (`0,30`). Weekdag 0 en 7 zijn allebei
 * zondag. Zijn dag én weekdag beperkt, dan telt het zoals in cron: de taak loopt als één van de twee klopt. Geen namen (`mon`, `jan`) en
 * geen `@daily`: een onbekende notatie is een fout, geen stille gok.
 *
 * Tijden gelden in de tijdzone van PHP. Bij de overgang naar zomertijd bestaat 2:00-2:59 niet; een taak die dan gepland staat, slaat die
 * dag over.
 */

declare(strict_types=1);

namespace Cma\Cron;

final class CronExpression
{
    private const GRENZEN = [[0, 59, 'minuut'], [0, 23, 'uur'], [1, 31, 'dag'], [1, 12, 'maand'], [0, 7, 'weekdag']];

    /** Zo ver kijkt previous()/next() hoogstens: genoeg voor 29 februari. */
    private const MAX_DAGEN = 366 * 5;

    /** @var list<list<int>> per veld de toegestane waarden, oplopend */
    private array $waarden = [];
    private bool $elkeDag;
    private bool $elkeWeekdag;

    public function __construct(private readonly string $expressie)
    {
        $velden = preg_split('/\s+/', trim($expressie)) ?: [];
        if (count($velden) !== 5) {
            throw new \InvalidArgumentException('Ongeldige planning "' . $expressie . '": verwacht vijf velden (minuut uur dag maand weekdag).');
        }
        foreach ($velden as $i => $veld) {
            $this->waarden[$i] = self::veld($veld, ...self::GRENZEN[$i]);
        }
        // Zondag als 7 is zondag als 0
        $this->waarden[4] = array_values(array_unique(array_map(static fn(int $d): int => $d % 7, $this->waarden[4])));
        sort($this->waarden[4]);
        $this->elkeDag = str_starts_with($velden[2], '*');
        $this->elkeWeekdag = str_starts_with($velden[4], '*');
    }

    public function __toString(): string
    {
        return trim($this->expressie);
    }

    /** Valt dit moment (op de minuut) in de planning? */
    public function matches(\DateTimeInterface $moment): bool
    {
        return in_array((int) $moment->format('i'), $this->waarden[0], true)
            && in_array((int) $moment->format('G'), $this->waarden[1], true)
            && $this->dagKlopt($moment);
    }

    /** Het laatste geplande moment op of vóór $moment, op de minuut; null als er in vijf jaar geen is. */
    public function previous(\DateTimeImmutable $moment): ?\DateTimeImmutable
    {
        $grens = $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'));
        $dag = $grens->setTime(0, 0);
        for ($i = 0; $i < self::MAX_DAGEN; $i++, $dag = $dag->modify('-1 day')) {
            if (!$this->dagKlopt($dag)) {
                continue;
            }
            foreach (array_reverse($this->waarden[1]) as $uur) {
                foreach (array_reverse($this->waarden[0]) as $minuut) {
                    $t = $this->tijdOp($dag, $uur, $minuut);
                    if ($t !== null && $t <= $grens) {
                        return $t;
                    }
                }
            }
        }
        return null;
    }

    /** Het eerste geplande moment ná $moment; null als er in vijf jaar geen is. */
    public function next(\DateTimeImmutable $moment): ?\DateTimeImmutable
    {
        $grens = $moment->setTime((int) $moment->format('G'), (int) $moment->format('i'));
        $dag = $grens->setTime(0, 0);
        for ($i = 0; $i < self::MAX_DAGEN; $i++, $dag = $dag->modify('+1 day')) {
            if (!$this->dagKlopt($dag)) {
                continue;
            }
            foreach ($this->waarden[1] as $uur) {
                foreach ($this->waarden[0] as $minuut) {
                    $t = $this->tijdOp($dag, $uur, $minuut);
                    if ($t !== null && $t > $grens) {
                        return $t;
                    }
                }
            }
        }
        return null;
    }

    private function dagKlopt(\DateTimeInterface $dag): bool
    {
        if (!in_array((int) $dag->format('n'), $this->waarden[3], true)) {
            return false;
        }
        $dagVanMaand = in_array((int) $dag->format('j'), $this->waarden[2], true);
        $weekdag = in_array((int) $dag->format('w'), $this->waarden[4], true);
        // Zoals in cron: begint een van beide met *, dan moeten ze allebei kloppen (bij een kale * altijd); anders één van de twee
        return $this->elkeDag || $this->elkeWeekdag ? $dagVanMaand && $weekdag : $dagVanMaand || $weekdag;
    }

    /** Dit uur en deze minuut op die dag, of null als die tijd die dag niet bestaat (de overgang naar zomertijd). */
    private function tijdOp(\DateTimeImmutable $dag, int $uur, int $minuut): ?\DateTimeImmutable
    {
        $t = $dag->setTime($uur, $minuut);
        return (int) $t->format('G') === $uur && (int) $t->format('i') === $minuut && $t->format('Y-m-d') === $dag->format('Y-m-d') ? $t : null;
    }

    /** @return list<int> */
    private static function veld(string $veld, int $min, int $max, string $naam): array
    {
        $waarden = [];
        foreach (explode(',', $veld) as $deel) {
            if (!preg_match('~^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$~', $deel, $m)) {
                throw new \InvalidArgumentException('Ongeldige ' . $naam . ' "' . $deel . '" in de planning.');
            }
            $stap = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 1;
            if ($m[1] === '*') {
                [$van, $tot] = [$min, $max];
            } else {
                $van = (int) $m[2];
                // "5/15" is vanaf 5 tot het einde in stappen van 15, "5" alleen 5
                $tot = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : ($stap > 1 || (isset($m[4]) && $m[4] !== '') ? $max : $van);
            }
            if ($van < $min || $tot > $max || $van > $tot || $stap < 1) {
                throw new \InvalidArgumentException('De ' . $naam . ' "' . $deel . '" valt buiten ' . $min . '-' . $max . '.');
            }
            for ($w = $van; $w <= $tot; $w += $stap) {
                $waarden[$w] = $w;
            }
        }
        ksort($waarden);
        return array_values($waarden);
    }
}
