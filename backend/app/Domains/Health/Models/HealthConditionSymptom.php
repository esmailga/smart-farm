<?php

namespace App\Domains\Health\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A symptom of a condition, weighted 1 (sometimes seen) to 5 (the telltale sign).
 * symptom_id is the symptom's root id.
 *
 * @property string $id
 * @property string $health_condition_id
 * @property string $symptom_id
 * @property int $weight
 */
class HealthConditionSymptom extends Model
{
    use HasUuids;

    public const MIN_WEIGHT = 1;

    public const MAX_WEIGHT = 5;

    protected $fillable = ['health_condition_id', 'symptom_id', 'weight'];

    protected $attributes = ['weight' => 3];

    protected function casts(): array
    {
        return ['weight' => 'integer'];
    }

    /** @return BelongsTo<HealthCondition, $this> */
    public function condition(): BelongsTo
    {
        return $this->belongsTo(HealthCondition::class, 'health_condition_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Symptom, $this> */
    public function symptom(): BelongsTo
    {
        return $this->belongsTo(Symptom::class)->withoutGlobalScopes();
    }
}
