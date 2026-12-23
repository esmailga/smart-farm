<?php

namespace App\Domains\Analytics\Support;

/** What went into one crop on one area in one season, and what came out. */
final class SeasonFact
{
    public float $kg = 0.0;

    public int $harvests = 0;

    public ?string $firstHarvest = null;

    public ?string $lastHarvest = null;

    public float $soldKg = 0.0;

    /** Sold kg whose price was not entered. */
    public float $unpricedKg = 0.0;

    public float $revenue = 0.0;

    /** @var array<string, float> cost category => amount in the organization's currency */
    public array $costs = [];

    public float $waterL = 0.0;

    public int $waterings = 0;

    /** Waterings recorded without litres. */
    public int $unmeasuredWaterings = 0;

    public int $cases = 0;

    public int $casePlants = 0;

    public ?float $ndvi = null;

    public ?float $fruitPerTree = null;

    /** @var array<string, array{value: float, method: string|null, test: string}> soil and leaf numbers, by "soil.ph" */
    public array $tests = [];

    /** @var array{rain: float, gdd: float, heat_days: int, frost_nights: int, chill_hours: int, days: int, et0: float}|null */
    public ?array $weather = null;

    /** @param array<string, float> $varieties variety id ('' for none) => kg */
    public function __construct(
        public readonly string $periodId,
        public readonly string $period,
        public readonly string $from,
        public readonly string $to,
        public readonly string $plotId,
        public readonly string $plot,
        public readonly string $cropId,
        public readonly ?float $areaM2,
        public readonly int $plants,
        public array $varieties = [],
    ) {}

    public function varietyId(): ?string
    {
        return count($this->varieties) === 1 ? (array_key_first($this->varieties) ?: null) : null;
    }

    public function cost(): float
    {
        return array_sum($this->costs);
    }

    public function hectares(): ?float
    {
        return $this->areaM2 !== null && $this->areaM2 > 0 ? $this->areaM2 / 10000 : null;
    }

    public function kgPerHa(): ?float
    {
        return $this->harvests > 0 && $this->hectares() !== null ? $this->kg / $this->hectares() : null;
    }

    public function kgPerTree(): ?float
    {
        return $this->harvests > 0 && $this->plants > 0 ? $this->kg / $this->plants : null;
    }

    /** Plants in health cases for every 100 plants. */
    public function casesPer100(): ?float
    {
        return $this->plants > 0 ? $this->casePlants / $this->plants * 100 : null;
    }

    /** Harvested kg for each m³ of irrigation water; null when some waterings have no litres. */
    public function kgPerM3(): ?float
    {
        return $this->harvests > 0 && $this->waterL > 0 && $this->unmeasuredWaterings === 0 ? $this->kg / ($this->waterL / 1000) : null;
    }
}
