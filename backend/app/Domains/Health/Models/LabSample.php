<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\SampleType;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sample sent to a lab, optionally to check one diagnosis, with the result text and file.
 *
 * @property string $id
 * @property string $health_case_id
 * @property string|null $diagnosis_id
 * @property SampleType $sample_type
 * @property Carbon $collected_on
 * @property string|null $lab_name
 * @property string|null $reference
 * @property Carbon|null $sent_on
 * @property Carbon|null $result_on
 * @property string|null $result
 * @property string|null $result_disk
 * @property string|null $result_path
 * @property string|null $result_name
 * @property string|null $created_by
 */
class LabSample extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'health_case_id', 'diagnosis_id', 'sample_type', 'collected_on', 'lab_name', 'reference', 'sent_on',
        'result_on', 'result', 'result_disk', 'result_path', 'result_name', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'sample_type' => SampleType::class,
            'collected_on' => 'date',
            'sent_on' => 'date',
            'result_on' => 'date',
        ];
    }

    public function hasResult(): bool
    {
        return $this->result_on !== null;
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class);
    }

    /** @return BelongsTo<Diagnosis, $this> */
    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }
}
