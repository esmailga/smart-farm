<?php

namespace App\Domains\Harvest\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A harvest (or a qat cut) planned for an area on a day, with the yield expected
 * from it. Plans that repeat (a cut every N days) create the next plan when done.
 *
 * @property string $id
 * @property string $farm_id
 * @property string|null $land_unit_id
 * @property string|null $season_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property Carbon $planned_on
 * @property string|null $expected_kg
 * @property string $expected_source
 * @property string|null $avg_fruit_g
 * @property int|null $repeat_every_days
 * @property HarvestPlanStatus $status
 * @property string|null $task_id
 * @property string|null $next_plan_id
 * @property string|null $notes
 */
class HarvestPlan extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'land_unit_id', 'season_id', 'crop_id', 'crop_variety_id', 'planned_on', 'expected_kg',
        'expected_source', 'avg_fruit_g', 'repeat_every_days', 'status', 'task_id', 'next_plan_id', 'notes', 'created_by',
    ];

    protected $attributes = ['status' => 'planned', 'expected_source' => 'manual'];

    protected function casts(): array
    {
        return [
            'planned_on' => 'date', 'status' => HarvestPlanStatus::class, 'expected_kg' => 'decimal:3',
            'avg_fruit_g' => 'decimal:2', 'repeat_every_days' => 'integer',
        ];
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

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }

    /** @return HasMany<Harvest, $this> */
    public function harvests(): HasMany
    {
        return $this->hasMany(Harvest::class);
    }
}
