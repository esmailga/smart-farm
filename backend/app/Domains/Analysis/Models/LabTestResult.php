<?php

namespace App\Domains\Analysis\Models;

use App\Domains\Analysis\Enums\LabMethod;
use App\Domains\Analysis\Enums\Measurement;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One number of a test, in the measurement's fixed unit.
 *
 * @property string $id
 * @property string $lab_test_id
 * @property Measurement $measurement
 * @property LabMethod|null $method
 * @property string $value
 */
class LabTestResult extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['lab_test_id', 'measurement', 'method', 'value'];

    protected function casts(): array
    {
        return ['measurement' => Measurement::class, 'method' => LabMethod::class, 'value' => 'decimal:4'];
    }

    /** @return BelongsTo<LabTest, $this> */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }
}
