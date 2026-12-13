<?php

namespace App\Filament\Rules;

use App\Domains\Reference\Models\UnitOverride;
use App\Domains\Reference\Policies\UnitOverridePolicy;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates the scope (whole organization or one farm) of a local unit size.
 *
 * Implicit so it also runs when no farm is picked: an empty farm means the
 * organization-wide size, which only organization owners may set.
 */
final class UnitOverrideScope implements ValidationRule
{
    /** Read by Laravel's InvokableValidationRule: run even when the value is empty. */
    public bool $implicit = true;

    public function __construct(
        private readonly ?string $organizationId,
        private readonly ?string $unitId,
        private readonly ?string $ignoreId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $farmId = filled($value) ? (string) $value : null;
        $organization = $this->organizationId ? Organization::query()->find($this->organizationId) : null;
        $user = auth()->user();

        if (! $organization || ! $user instanceof User || ! app(UnitOverridePolicy::class)->canSetFor($user, $organization, $farmId)) {
            $fail(__('messages.unit_override_not_allowed'));

            return;
        }

        $exists = UnitOverride::query()->withoutGlobalScopes()
            ->where('unit_id', $this->unitId)
            ->where('organization_id', $organization->id)
            ->when($farmId, fn ($q) => $q->where('farm_id', $farmId), fn ($q) => $q->whereNull('farm_id'))
            ->when($this->ignoreId, fn ($q) => $q->whereKeyNot($this->ignoreId))
            ->exists();

        if ($exists) {
            $fail(__('messages.unit_override_exists'));
        }
    }
}
