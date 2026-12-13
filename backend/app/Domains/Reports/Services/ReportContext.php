<?php

namespace App\Domains\Reports\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

final readonly class ReportContext
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public Organization $organization,
        public Farm $farm,
        public ?User $user,
        public array $parameters,
        public string $locale,
    ) {}
}
