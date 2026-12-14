<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A store on one farm, or shared by the whole organization when farm_id is null.
 *
 * @property string $id
 * @property string|null $farm_id
 * @property string $name
 * @property string|null $code
 * @property bool $is_active
 * @property-read Farm|null $farm
 */
class Warehouse extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = ['organization_id', 'farm_id', 'name', 'code', 'notes', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** Warehouses a farm can use: its own and the organization's shared ones. */
    public function scopeForFarm($query, string $farmId): void
    {
        $query->where(fn ($q) => $q->where('farm_id', $farmId)->orWhereNull('farm_id'));
    }
}
