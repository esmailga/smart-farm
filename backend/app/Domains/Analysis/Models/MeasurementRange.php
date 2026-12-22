<?php

namespace App\Domains\Analysis\Models;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\Measurement;
use App\Domains\Catalogue\Models\Crop;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the platform's admins count as low and high for one measurement, for every crop or
 * one crop, and for any lab method or one. Used by every organization.
 *
 * @property string $id
 * @property AnalysisKind $kind
 * @property Measurement $measurement
 * @property string|null $crop_id
 * @property LabMethod|null $method
 * @property string|null $low_below
 * @property string|null $high_above
 * @property string|null $raise_percent how much more fertilizer to suggest when low
 * @property string|null $reduce_percent how much less when high
 * @property string|null $notes
 */
class MeasurementRange extends Model
{
    use HasUuids, LogsAllActivity;

    protected $fillable = ['kind', 'measurement', 'crop_id', 'method', 'low_below', 'high_above', 'raise_percent', 'reduce_percent', 'notes'];

    protected function casts(): array
    {
        return [
            'kind' => AnalysisKind::class,
            'measurement' => Measurement::class,
            'method' => LabMethod::class,
            'low_below' => 'decimal:4',
            'high_above' => 'decimal:4',
            'raise_percent' => 'decimal:2',
            'reduce_percent' => 'decimal:2',
        ];
    }

    public function levelOf(float $value): Level
    {
        return match (true) {
            $this->low_below !== null && $value < (float) $this->low_below => Level::Low,
            $this->high_above !== null && $value > (float) $this->high_above => Level::High,
            default => Level::Suitable,
        };
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }
}
