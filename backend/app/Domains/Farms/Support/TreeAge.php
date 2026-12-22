<?php

namespace App\Domains\Farms\Support;

use Carbon\CarbonImmutable;

/**
 * A range of years of a tree's life, both ends included. Year 1 is the first 12 months after
 * planting. An open end has no limit; a range with both ends open covers every tree, also
 * those without a planting date.
 */
final readonly class TreeAge
{
    public function __construct(public ?int $from = null, public ?int $to = null) {}

    public function isAny(): bool
    {
        return ($this->from === null || $this->from <= 1) && $this->to === null;
    }

    /** Trees of the range were planted after the first date and on or before the second. @return array{0: string|null, 1: string|null} */
    public function plantedBetween(CarbonImmutable $on): array
    {
        return [
            $this->to !== null ? $on->subYearsNoOverflow($this->to)->toDateString() : null,
            $this->from !== null && $this->from > 1 ? $on->subYearsNoOverflow($this->from - 1)->toDateString() : null,
        ];
    }

    public function includes(?string $plantedOn, CarbonImmutable $on): bool
    {
        if ($this->isAny()) {
            return true;
        }
        if ($plantedOn === null) {
            return false;
        }
        [$after, $until] = $this->plantedBetween($on);
        $plantedOn = substr($plantedOn, 0, 10);

        return ($after === null || $plantedOn > $after) && ($until === null || $plantedOn <= $until);
    }

    public function label(): ?string
    {
        return match (true) {
            $this->isAny() => null,
            $this->to === null => __('history.tree_age_from', ['from' => $this->from]),
            ($this->from ?? 1) === $this->to => __('history.tree_age_one', ['year' => $this->to]),
            default => __('history.tree_age', ['from' => $this->from ?? 1, 'to' => $this->to]),
        };
    }
}
