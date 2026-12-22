<?php

namespace App\Domains\Irrigation\Models;

use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Farms\Support\TreeAge;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Watering in one growth stage (or all year when it has no stage): the method, how often,
 * how much, and the water source.
 *
 * @property string $id
 * @property string $irrigation_plan_id
 * @property string|null $blueprint_line_id the blueprint line this one was copied from
 * @property string|null $growth_stage_id
 * @property IrrigationMethod $method
 * @property int|null $every_days
 * @property string|null $litres_per_tree
 * @property string|null $litres_per_m2 the same number as millimetres of water
 * @property string|null $hours
 * @property int|null $age_from first year of the trees' life the line is for
 * @property int|null $age_to last year, included
 * @property string|null $irrigation_asset_id
 * @property string|null $notes
 * @property int $sort
 */
class IrrigationPlanLine extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['irrigation_plan_id', 'blueprint_line_id', 'growth_stage_id', 'method', 'every_days', 'litres_per_tree', 'litres_per_m2', 'hours', 'age_from', 'age_to', 'irrigation_asset_id', 'notes', 'sort'];

    protected function casts(): array
    {
        return ['method' => IrrigationMethod::class, 'every_days' => 'integer', 'sort' => 'integer', 'age_from' => 'integer', 'age_to' => 'integer'];
    }

    public function age(): TreeAge
    {
        return new TreeAge($this->age_from, $this->age_to);
    }

    /** A short description, e.g. "Drip · every 3 days · 40 L per tree · Well 1". */
    public function summary(): string
    {
        return collect([
            $this->method->getLabel(),
            $this->every_days ? __('history.every_days', ['days' => $this->every_days]) : null,
            $this->litres_per_tree !== null ? __('history.litres_per_tree', ['litres' => rtrim(rtrim((string) $this->litres_per_tree, '0'), '.')]) : null,
            $this->litres_per_m2 !== null ? __('history.litres_per_m2', ['litres' => rtrim(rtrim((string) $this->litres_per_m2, '0'), '.')]) : null,
            $this->hours !== null ? __('history.hours', ['hours' => rtrim(rtrim((string) $this->hours, '0'), '.')]) : null,
            $this->source?->name,
            $this->age()->label(),
        ])->filter()->implode(' · ');
    }

    /** @return BelongsTo<IrrigationPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(IrrigationPlan::class, 'irrigation_plan_id');
    }

    /** @return BelongsTo<GrowthStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(GrowthStage::class, 'growth_stage_id');
    }

    /** @return BelongsTo<IrrigationAsset, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(IrrigationAsset::class, 'irrigation_asset_id')->withoutGlobalScopes()->withTrashed();
    }
}
