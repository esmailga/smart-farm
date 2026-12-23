<?php

namespace App\Domains\Health\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The doctor's treatment plan for a case: products and doses (lines), how many
 * applications at what interval, and when to follow up. Signed with the doctor's name
 * and time; a signed version never changes, a new version replaces it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $health_case_id
 * @property string|null $diagnosis_id
 * @property int $version
 * @property string|null $supersedes_id
 * @property PrescriptionStatus $status
 * @property Carbon $starts_on
 * @property int $applications
 * @property int $interval_days
 * @property int $follow_up_days
 * @property string|null $instructions
 * @property string|null $safety_notes
 * @property string|null $created_by
 * @property string|null $signed_by
 * @property string|null $signed_name
 * @property Carbon|null $signed_at
 */
class Prescription extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'health_case_id', 'diagnosis_id', 'version', 'supersedes_id', 'status', 'starts_on',
        'applications', 'interval_days', 'follow_up_days', 'instructions', 'safety_notes', 'created_by', 'signed_by', 'signed_name', 'signed_at',
    ];

    protected $attributes = ['status' => 'draft', 'version' => 1, 'applications' => 1, 'interval_days' => 0, 'follow_up_days' => 7];

    protected function casts(): array
    {
        return [
            'status' => PrescriptionStatus::class,
            'version' => 'integer',
            'starts_on' => 'date',
            'applications' => 'integer',
            'interval_days' => 'integer',
            'follow_up_days' => 'integer',
            'signed_at' => 'datetime',
        ];
    }

    /** The date on the farm when it was signed: the first day it may be applied. */
    public function signedOn(Farm $farm): ?string
    {
        return $this->signed_at?->copy()->setTimezone($farm->timezone)->toDateString();
    }

    /** "#12 · v2" */
    public function reference(?HealthCase $case = null): string
    {
        $case ??= $this->healthCase;

        return ($case?->reference() ?? '').' · v'.$this->version;
    }

    /** Planned date of each application. @return list<Carbon> */
    public function schedule(): array
    {
        $dates = [];
        for ($i = 0; $i < max(1, $this->applications); $i++) {
            $dates[] = $this->starts_on->copy()->addDays($i * $this->interval_days);
        }

        return $dates;
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<Diagnosis, $this> */
    public function diagnosis(): BelongsTo
    {
        return $this->belongsTo(Diagnosis::class);
    }

    /** @return HasMany<PrescriptionLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PrescriptionLine::class)->orderBy('sort');
    }

    /** @return HasMany<PrescriptionApplication, $this> */
    public function applicationRuns(): HasMany
    {
        return $this->hasMany(PrescriptionApplication::class)->orderBy('sequence');
    }

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }
}
