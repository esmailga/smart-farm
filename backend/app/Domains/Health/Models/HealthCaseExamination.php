<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\CaseSeverity;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A doctor's look at a case: symptoms seen, severity, share of plants affected, photos.
 *
 * @property string $id
 * @property string $health_case_id
 * @property Carbon $examined_on
 * @property CaseSeverity $severity
 * @property int|null $percent_affected
 * @property string|null $notes
 * @property string|null $examined_by
 */
class HealthCaseExamination extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['health_case_id', 'examined_on', 'severity', 'percent_affected', 'notes', 'examined_by'];

    protected function casts(): array
    {
        return [
            'examined_on' => 'date',
            'severity' => CaseSeverity::class,
            'percent_affected' => 'integer',
        ];
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class);
    }

    /** @return HasMany<HealthCaseSymptom, $this> */
    public function symptoms(): HasMany
    {
        return $this->hasMany(HealthCaseSymptom::class);
    }

    /** @return HasMany<HealthCasePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(HealthCasePhoto::class);
    }

    /** @return BelongsTo<User, $this> */
    public function examiner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'examined_by');
    }
}
