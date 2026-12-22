<?php

namespace App\Domains\Calendar\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Trees or sections of a crop whose calendar counts from the same day. */
final readonly class CropCycle
{
    /**
     * @param  string|null  $section  the section that has its own day 0, or null for everything else on the farm
     * @param  Collection<int, string>  $plantedDates
     * @param  list<string>  $ownSections  with no section: those that have a cycle of their own
     */
    public function __construct(
        public ?string $section,
        public ?CarbonImmutable $reference,
        public Collection $plantedDates,
        public array $ownSections = [],
    ) {}
}
