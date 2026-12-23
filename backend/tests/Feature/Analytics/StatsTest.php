<?php

namespace Tests\Feature\Analytics;

use App\Domains\Analytics\Support\Stats;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Checked against published t tables and textbook examples. */
class StatsTest extends TestCase
{
    #[Test]
    public function t_values_match_the_tables(): void
    {
        foreach ([1 => 12.7062, 2 => 4.3027, 5 => 2.5706, 10 => 2.2281, 30 => 2.0423, 120 => 1.9799] as $df => $t) {
            $this->assertEqualsWithDelta($t, Stats::tCritical($df), 0.0002, "df {$df}");
        }
        $this->assertEqualsWithDelta(0.07339, Stats::tTwoSided(2.0, 10), 0.00002);
        $this->assertEqualsWithDelta(0.5, Stats::tTwoSided(1.0, 1), 0.00001);
        $this->assertEqualsWithDelta(1.0, Stats::tTwoSided(0.0, 7), 0.00001);
    }

    #[Test]
    public function two_groups_in_one_season_give_the_ordinary_t_test(): void
    {
        // Averages 3 and 6 with a pooled variance of 1: t = 3 / sqrt(2/3) = 3.674 with 4 degrees of freedom.
        $points = array_map(fn (array $p) => ['group' => 's', 'x' => $p[0], 'y' => $p[1]], [[0.0, 2.0], [0.0, 3.0], [0.0, 4.0], [1.0, 5.0], [1.0, 6.0], [1.0, 7.0]]);
        $r = Stats::effectWithin($points);
        $this->assertEqualsWithDelta(3.0, $r['effect'], 1e-9);
        $this->assertEqualsWithDelta(0.02131, $r['p'], 0.0001);
        $this->assertEqualsWithDelta(3 - 2.7764 * sqrt(2 / 3), $r['low'], 0.001);
        $this->assertSame([6, 1], [$r['n'], $r['groups']]);
    }

    #[Test]
    public function a_good_season_is_not_taken_for_an_effect(): void
    {
        // Everything doubles in the second season, when most areas got it; inside each season there is no difference.
        $r = Stats::effectWithin([
            ['group' => 'a', 'x' => 0.0, 'y' => 10.0], ['group' => 'a', 'x' => 0.0, 'y' => 10.0], ['group' => 'a', 'x' => 1.0, 'y' => 10.0],
            ['group' => 'b', 'x' => 0.0, 'y' => 20.0], ['group' => 'b', 'x' => 1.0, 'y' => 20.0], ['group' => 'b', 'x' => 1.0, 'y' => 20.0],
        ]);
        $this->assertEqualsWithDelta(0.0, $r['effect'], 1e-9);
        // A season where every area got it says nothing.
        $this->assertNull(Stats::effectWithin([['group' => 'a', 'x' => 1.0, 'y' => 5.0], ['group' => 'a', 'x' => 1.0, 'y' => 9.0]]));
    }

    #[Test]
    public function correlation_needs_five_pairs(): void
    {
        $pairs = [[1.0, 2.0], [2.0, 1.0], [3.0, 4.0], [4.0, 3.0], [5.0, 5.0]];
        $r = Stats::correlation($pairs);
        $this->assertEqualsWithDelta(0.8, $r['r'], 1e-9);
        $this->assertEqualsWithDelta(0.1041, $r['p'], 0.0001);
        $this->assertNull(Stats::correlation(array_slice($pairs, 0, 4)));
        $this->assertNull(Stats::correlation(array_fill(0, 6, [1.0, 2.0])));
    }
}
