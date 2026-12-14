<?php

namespace App\Domains\Calendar\Models;

use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Catalogue\Enums\CropLifecycle;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Exceptions\MissingOrganizationException;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * When each growth stage of a crop (or one variety) is expected.
 *
 * Platform default: organization_id null. An organization's own: farm_id null.
 * One farm's (set by its manager): farm_id set. The most specific one applies.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string|null $farm_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property CalendarMode $mode
 * @property CalendarReference|null $reference
 * @property-read Collection<int, CropCalendarStage> $stages
 */
class CropCalendar extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['organization_id', 'farm_id', 'crop_id', 'crop_variety_id', 'mode', 'reference', 'notes'];

    protected $attributes = ['mode' => 'days'];

    protected function casts(): array
    {
        return ['mode' => CalendarMode::class, 'reference' => CalendarReference::class];
    }

    protected static function booted(): void
    {
        // Inside an organization: the platform calendars plus the organization's own.
        static::addGlobalScope('calendar_visibility', function (Builder $builder): void {
            if (! tenancy()->initialized) {
                return;
            }
            $builder->where(fn (Builder $q) => $q->whereNull('crop_calendars.organization_id')->orWhere('crop_calendars.organization_id', tenant()->getTenantKey()));
        });

        static::creating(function (CropCalendar $calendar): void {
            if (! $calendar->organization_id && tenancy()->initialized) {
                $calendar->organization_id = tenant()->getTenantKey();
            }
            if ($calendar->farm_id && ! $calendar->organization_id) {
                throw MissingOrganizationException::for($calendar);
            }
        });

        static::saving(function (CropCalendar $calendar): void {
            if ($calendar->mode === CalendarMode::Months) {
                $calendar->reference = null;
            } elseif ($calendar->reference === null) {
                $lifecycle = Crop::query()->withoutGlobalScopes()->whereKey($calendar->crop_id)->first()?->lifecycle;
                $calendar->reference = $lifecycle === CropLifecycle::Annual ? CalendarReference::Planting : CalendarReference::Season;
            }
        });
    }

    /** @return HasMany<CropCalendarStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(CropCalendarStage::class)->orderBy('sort')->orderBy('starts_at');
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<CropVariety, $this> */
    public function variety(): BelongsTo
    {
        return $this->belongsTo(CropVariety::class, 'crop_variety_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    public function level(): string
    {
        return match (true) {
            $this->organization_id === null => 'platform',
            $this->farm_id === null => 'organization',
            default => 'farm',
        };
    }
}
