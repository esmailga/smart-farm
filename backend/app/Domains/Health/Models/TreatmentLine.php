<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\DoseUnit;
use App\Domains\Health\Enums\TreatmentMethod;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One active ingredient of a treatment with its dose range, for one crop (root id) or any
 * crop (crop_id null), how it is applied, how often and the usual pre-harvest interval.
 * The actual product comes from the organization's stock when a doctor prescribes it.
 *
 * @property string $id
 * @property string $treatment_id
 * @property string $active_ingredient
 * @property string|null $crop_id
 * @property string|null $dose_min
 * @property string|null $dose_max
 * @property DoseUnit|null $dose_unit
 * @property TreatmentMethod $method
 * @property int|null $repeats
 * @property int|null $interval_days
 * @property int|null $phi_days
 * @property int $sort
 */
class TreatmentLine extends Model
{
    use HasUuids;

    protected $fillable = [
        'treatment_id', 'active_ingredient', 'crop_id', 'dose_min', 'dose_max', 'dose_unit', 'method',
        'repeats', 'interval_days', 'phi_days', 'sort',
    ];

    protected $attributes = ['sort' => 0];

    protected function casts(): array
    {
        return [
            'dose_min' => 'decimal:4',
            'dose_max' => 'decimal:4',
            'dose_unit' => DoseUnit::class,
            'method' => TreatmentMethod::class,
            'repeats' => 'integer',
            'interval_days' => 'integer',
            'phi_days' => 'integer',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Treatment, $this> */
    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    /** "1.5–2 ml per litre", "2 g per plant", or null when no dose is given. */
    public function doseLabel(): ?string
    {
        if ($this->dose_min === null && $this->dose_max === null) {
            return null;
        }
        $format = fn (?string $v) => $v === null ? null : rtrim(rtrim($v, '0'), '.');
        $min = $format($this->dose_min);
        $max = $format($this->dose_max);
        $range = ($min !== null && $max !== null && $min !== $max) ? "{$min}–{$max}" : ($min ?? $max);

        return trim($range.' '.($this->dose_unit?->getLabel() ?? ''));
    }
}
