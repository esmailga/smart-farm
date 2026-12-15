<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\DiagnosisConfidence;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A condition (knowledge base root id) the doctor thinks causes the problem, with a
 * confidence. Provisional until confirmed (often after a lab result) or ruled out.
 *
 * @property string $id
 * @property string $health_case_id
 * @property string $health_condition_id
 * @property DiagnosisConfidence $confidence
 * @property DiagnosisStatus $status
 * @property string|null $notes
 * @property string|null $diagnosed_by
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 */
class Diagnosis extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $table = 'diagnoses';

    protected $fillable = ['health_case_id', 'health_condition_id', 'confidence', 'status', 'notes', 'diagnosed_by', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return [
            'confidence' => DiagnosisConfidence::class,
            'status' => DiagnosisStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class);
    }

    /** The global or organization condition the root id points at (not the customised copy). */
    public function condition(): BelongsTo
    {
        return $this->belongsTo(HealthCondition::class, 'health_condition_id')->withoutGlobalScopes();
    }

    /** @return HasMany<LabSample, $this> */
    public function labSamples(): HasMany
    {
        return $this->hasMany(LabSample::class);
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diagnosed_by');
    }
}
