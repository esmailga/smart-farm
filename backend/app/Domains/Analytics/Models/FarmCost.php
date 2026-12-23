<?php

namespace App\Domains\Analytics\Models;

use App\Domains\Analytics\Enums\CostCategory;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Money spent on a farm that no other record holds: wages, water, diesel, rent.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $land_unit_id null: the whole farm
 * @property CostCategory $category
 * @property string $amount
 * @property string $currency
 * @property Carbon $spent_on
 * @property Carbon|null $covers_until
 * @property string|null $notes
 * @property string|null $created_by
 */
class FarmCost extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'category', 'amount', 'currency', 'spent_on', 'covers_until', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['category' => CostCategory::class, 'amount' => 'decimal:2', 'spent_on' => 'date', 'covers_until' => 'date'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withTrashed();
    }
}
