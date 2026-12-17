<?php

namespace App\Domains\Health\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Health\Enums\CaseOutcome;
use App\Domains\Health\Enums\CasePriority;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseSource;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\CaseTarget;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A plant health problem on chosen plants or an area of a farm: reported from the field
 * (photos and symptoms), examined and diagnosed by a doctor, treated and followed up.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property int $number
 * @property CaseTarget $target
 * @property string|null $land_unit_id
 * @property string|null $crop_id
 * @property CaseSource $source
 * @property CaseStatus $status
 * @property CaseSeverity $severity
 * @property CasePriority $priority
 * @property string|null $description
 * @property string|null $opened_by
 * @property Carbon $opened_at
 * @property string|null $assigned_to
 * @property CaseOutcome|null $outcome
 * @property string|null $closing_note
 * @property string|null $closed_by
 * @property Carbon|null $closed_at
 */
class HealthCase extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'number', 'target', 'land_unit_id', 'crop_id', 'source', 'status', 'severity',
        'priority', 'description', 'opened_by', 'opened_at', 'assigned_to', 'outcome', 'closing_note', 'closed_by', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'target' => CaseTarget::class,
            'source' => CaseSource::class,
            'status' => CaseStatus::class,
            'severity' => CaseSeverity::class,
            'priority' => CasePriority::class,
            'outcome' => CaseOutcome::class,
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** "#12" */
    public function reference(): string
    {
        return '#'.$this->number;
    }

    /** @param  Builder<HealthCase>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('health_cases.status', '!=', CaseStatus::Closed->value);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withTrashed();
    }

    /** @return BelongsToMany<Plant, $this> */
    public function plants(): BelongsToMany
    {
        return $this->belongsToMany(Plant::class, 'health_case_plants');
    }

    /**
     * Stems of banana mats the problem was seen on (optional; the case is on the mats).
     *
     * @return BelongsToMany<PlantStem, $this>
     */
    public function stems(): BelongsToMany
    {
        return $this->belongsToMany(PlantStem::class, 'health_case_stems')->orderBy('number');
    }

    /** @return HasMany<HealthCaseSymptom, $this> */
    public function symptoms(): HasMany
    {
        return $this->hasMany(HealthCaseSymptom::class);
    }

    /** @return HasMany<HealthCaseExamination, $this> */
    public function examinations(): HasMany
    {
        return $this->hasMany(HealthCaseExamination::class)->orderByDesc('examined_on')->orderByDesc('created_at');
    }

    /** @return HasMany<HealthCasePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(HealthCasePhoto::class)->orderBy('created_at');
    }

    /** @return HasMany<Diagnosis, $this> */
    public function diagnoses(): HasMany
    {
        return $this->hasMany(Diagnosis::class)->orderBy('created_at');
    }

    /** @return HasMany<LabSample, $this> */
    public function labSamples(): HasMany
    {
        return $this->hasMany(LabSample::class)->orderByDesc('collected_on');
    }

    /** @return HasMany<Prescription, $this> */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class)->orderByDesc('version');
    }

    /** @return BelongsTo<User, $this> */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<User, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
