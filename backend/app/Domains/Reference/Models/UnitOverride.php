<?php

namespace App\Domains\Reference\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Reference\Exceptions\UnitConversionException;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Organization-wide (farm_id null) or farm-specific value of an adjustable unit.
 *
 * @property string $id
 * @property string $unit_id
 * @property string|null $farm_id
 * @property string $to_base_factor
 */
class UnitOverride extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity;

    protected $fillable = ['unit_id', 'organization_id', 'farm_id', 'to_base_factor', 'notes'];

    protected $attributes = ['farm_id' => null, 'notes' => null];

    protected function casts(): array
    {
        return ['to_base_factor' => 'string'];
    }

    protected static function booted(): void
    {
        static::saving(function (UnitOverride $override): void {
            $unit = Unit::query()->find($override->unit_id);
            if (! $unit?->is_adjustable) {
                throw UnitConversionException::notAdjustable($unit->code ?? (string) $override->unit_id);
            }

            // `saving` runs before BelongsToOrganization's `creating` hook, so fill it here too.
            if (! $override->organization_id && tenancy()->initialized) {
                $override->organization_id = tenant()->getTenantKey();
            }

            if ($override->farm_id !== null) {
                $farmOrganization = Farm::query()->withoutGlobalScopes()->whereKey($override->farm_id)->value('organization_id');
                if ($farmOrganization !== $override->organization_id) {
                    throw new \LogicException('The farm does not belong to this organization.');
                }
            }
        });
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }
}
