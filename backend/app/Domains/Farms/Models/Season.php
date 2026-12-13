<?php

namespace App\Domains\Farms\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A growing season. Every agronomic record is linked to a season so that
 * reports can compare season against season.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $farm_id
 * @property string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 */
class Season extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = ['organization_id', 'farm_id', 'name', 'starts_on', 'ends_on'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /**
     * Seasons that apply to a farm on a date: the farm's own seasons, plus
     * organization-wide seasons (farm_id null). A farm-specific season wins.
     *
     * @param  Builder<Season>  $query
     */
    public function scopeCoveringDate(Builder $query, Farm $farm, \DateTimeInterface $date): void
    {
        $query->where('organization_id', $farm->organization_id)
            ->where(fn (Builder $q) => $q->where('farm_id', $farm->id)->orWhereNull('farm_id'))
            ->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)
            ->orderByRaw('farm_id IS NULL'); // farm-specific first
    }

    public static function forFarmOn(Farm $farm, \DateTimeInterface $date): ?self
    {
        return static::query()->coveringDate($farm, $date)->first();
    }
}
