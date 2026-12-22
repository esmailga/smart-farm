<?php

namespace App\Domains\Analytics\Support;

/** The few statistics the analyses need. Everything returns null when there isn't enough data. */
final class Stats
{
    /** @param list<float> $values */
    public static function mean(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    /**
     * Effect of x on y inside groups (for example seasons): both are measured from their
     * group's average first, so a good or bad season doesn't pass for an effect. Groups
     * where x never changes tell nothing about it and are left out.
     *
     * @param  list<array{group: string, x: float, y: float}>  $points
     * @return array{effect: float, low: float|null, high: float|null, p: float|null, n: int, groups: int}|null
     */
    public static function effectWithin(array $points): ?array
    {
        $groups = [];
        foreach ($points as $p) {
            $groups[$p['group']][] = $p;
        }
        $sxx = $sxy = $syy = 0.0;
        $n = $used = 0;
        foreach ($groups as $rows) {
            $xs = array_column($rows, 'x');
            if (count(array_unique($xs)) < 2) {
                continue;
            }
            $mx = self::mean($xs);
            $my = self::mean(array_column($rows, 'y'));
            foreach ($rows as $r) {
                $sxx += ($r['x'] - $mx) ** 2;
                $sxy += ($r['x'] - $mx) * ($r['y'] - $my);
                $syy += ($r['y'] - $my) ** 2;
            }
            $n += count($rows);
            $used++;
        }
        if ($sxx <= 0.0) {
            return null;
        }
        $effect = $sxy / $sxx;
        $df = $n - $used - 1;
        if ($df < 1) {
            return ['effect' => $effect, 'low' => null, 'high' => null, 'p' => null, 'n' => $n, 'groups' => $used];
        }
        $error = sqrt(max(0.0, $syy - $effect * $sxy) / $df / $sxx);
        $margin = self::tCritical($df) * $error;

        return [
            'effect' => $effect, 'low' => $effect - $margin, 'high' => $effect + $margin,
            'p' => $error > 0 ? self::tTwoSided($effect / $error, $df) : ($effect == 0.0 ? 1.0 : 0.0),
            'n' => $n, 'groups' => $used,
        ];
    }

    /**
     * Pearson correlation, from at least 5 pairs.
     *
     * @param  list<array{0: float, 1: float}>  $pairs
     * @return array{r: float, p: float, n: int}|null
     */
    public static function correlation(array $pairs): ?array
    {
        $n = count($pairs);
        if ($n < 5) {
            return null;
        }
        $mx = self::mean(array_column($pairs, 0));
        $my = self::mean(array_column($pairs, 1));
        $sxx = $sxy = $syy = 0.0;
        foreach ($pairs as [$x, $y]) {
            $sxx += ($x - $mx) ** 2;
            $syy += ($y - $my) ** 2;
            $sxy += ($x - $mx) * ($y - $my);
        }
        if ($sxx <= 0.0 || $syy <= 0.0) {
            return null;
        }
        $r = max(-1.0, min(1.0, $sxy / sqrt($sxx * $syy)));
        $p = abs($r) >= 1.0 ? 0.0 : self::tTwoSided($r * sqrt(($n - 2) / (1 - $r * $r)), $n - 2);

        return ['r' => $r, 'p' => $p, 'n' => $n];
    }

    /** Chance of a t at least this far from zero in either direction. */
    public static function tTwoSided(float $t, int $df): float
    {
        return self::incompleteBeta($df / ($df + $t * $t), $df / 2, 0.5);
    }

    /** The t that 95 % of values stay within. */
    public static function tCritical(int $df, float $alpha = 0.05): float
    {
        $low = 0.0;
        $high = 1000.0;
        for ($i = 0; $i < 80; $i++) {
            $mid = ($low + $high) / 2;
            self::tTwoSided($mid, $df) > $alpha ? $low = $mid : $high = $mid;
        }

        return ($low + $high) / 2;
    }

    /** Regularised incomplete beta function, by its continued fraction (Lentz). */
    private static function incompleteBeta(float $x, float $a, float $b): float
    {
        if ($x <= 0.0 || $x >= 1.0) {
            return $x <= 0.0 ? 0.0 : 1.0;
        }
        if ($x > ($a + 1) / ($a + $b + 2)) {
            return 1.0 - self::incompleteBeta(1.0 - $x, $b, $a);
        }
        $front = exp(self::logGamma($a + $b) - self::logGamma($a) - self::logGamma($b) + $a * log($x) + $b * log(1.0 - $x)) / $a;
        $tiny = 1e-300;
        $c = 1.0;
        $d = 1.0 - ($a + $b) * $x / ($a + 1);
        $d = 1.0 / (abs($d) < $tiny ? $tiny : $d);
        $f = $d;
        for ($m = 1; $m <= 300; $m++) {
            $even = $m * ($b - $m) * $x / (($a + 2 * $m - 1) * ($a + 2 * $m));
            $odd = -($a + $m) * ($a + $b + $m) * $x / (($a + 2 * $m) * ($a + 2 * $m + 1));
            foreach ([$even, $odd] as $step) {
                $d = 1.0 + $step * $d;
                $d = 1.0 / (abs($d) < $tiny ? $tiny : $d);
                $c = 1.0 + $step / $c;
                $c = abs($c) < $tiny ? $tiny : $c;
                $f *= $c * $d;
            }
            if (abs($c * $d - 1.0) < 1e-12) {
                break;
            }
        }

        return min(1.0, $front * $f);
    }

    /** log Γ for the whole and half numbers used here, stepped up to where Stirling's series is exact enough. */
    private static function logGamma(float $x): float
    {
        $shift = 0.0;
        while ($x < 10) {
            $shift -= log($x);
            $x++;
        }

        return $shift + ($x - 0.5) * log($x) - $x + 0.5 * log(2 * M_PI) + 1 / (12 * $x) - 1 / (360 * $x ** 3) + 1 / (1260 * $x ** 5);
    }
}
