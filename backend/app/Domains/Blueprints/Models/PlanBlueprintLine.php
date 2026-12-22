<?php

namespace App\Domains\Blueprints\Models;

use App\Domains\Blueprints\Enums\DoseBasis;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Support\Concerns\HasTranslatableInputs;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a plan blueprint: a fertilizer with a dose per tree or per hectare, or a way
 * of watering, in one growth stage (or at any time, with no stage).
 *
 * @property string $id
 * @property string $plan_blueprint_id
 * @property string|null $growth_stage_id
 * @property string $method
 * @property string|null $notes
 * @property int $sort
 * @property string|null $product
 * @property string|null $quantity
 * @property string|null $unit
 * @property DoseBasis|null $basis
 * @property string|null $timing
 * @property int|null $every_days
 * @property string|null $litres_per_tree
 * @property string|null $hours
 * @property string|null $litres_per_m2
 * @property int|null $age_from first year of the trees' life the line is for
 * @property int|null $age_to last year, included
 */
class PlanBlueprintLine extends Model
{
    use HasTranslatableInputs, HasUuids, LogsAllActivity;

    /** @var list<string> */
    public array $translatable = ['product', 'timing', 'notes'];

    protected $fillable = [
        'plan_blueprint_id', 'growth_stage_id', 'method', 'notes', 'notes_translations', 'sort',
        'product', 'product_translations', 'quantity', 'unit', 'basis', 'timing', 'timing_translations',
        'every_days', 'litres_per_tree', 'litres_per_m2', 'hours', 'age_from', 'age_to',
    ];

    protected function casts(): array
    {
        return ['basis' => DoseBasis::class, 'sort' => 'integer', 'every_days' => 'integer', 'age_from' => 'integer', 'age_to' => 'integer'];
    }

    /** @return BelongsTo<PlanBlueprint, $this> */
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(PlanBlueprint::class, 'plan_blueprint_id');
    }

    /** @return BelongsTo<GrowthStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(GrowthStage::class, 'growth_stage_id');
    }
}
