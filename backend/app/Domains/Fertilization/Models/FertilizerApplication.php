<?php

namespace App\Domains\Fertilization\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A fertilizer applied on a farm, with the actual amount used in each section. The amounts
 * come out of stock; the plan line (if any) keeps the planned amounts for comparison.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string|null $fertilization_plan_id
 * @property string|null $fertilization_plan_line_id
 * @property string $item_id
 * @property string $warehouse_id
 * @property ApplicationMethod $method
 * @property Carbon $applied_on
 * @property string|null $notes
 * @property string|null $created_by
 */
class FertilizerApplication extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'fertilization_plan_id', 'fertilization_plan_line_id', 'item_id', 'warehouse_id',
        'method', 'applied_on', 'notes', 'created_by', 'weather',
    ];

    protected function casts(): array
    {
        return ['method' => ApplicationMethod::class, 'applied_on' => 'date', 'weather' => 'array'];
    }

    /** @return HasMany<FertilizerApplicationArea, $this> */
    public function areas(): HasMany
    {
        return $this->hasMany(FertilizerApplicationArea::class);
    }

    /** @return BelongsTo<FertilizationPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlan::class, 'fertilization_plan_id')->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<FertilizationPlanLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(FertilizationPlanLine::class, 'fertilization_plan_line_id');
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
