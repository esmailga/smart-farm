<?php

namespace App\Domains\Analysis\Models;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\SoilTexture;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One soil, irrigation water or leaf sample, its results and the advice written from them.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property AnalysisKind $kind
 * @property string|null $land_unit_id
 * @property string|null $irrigation_asset_id
 * @property string|null $crop_id
 * @property Carbon|null $sampled_on null: asked for, sample not taken yet
 * @property string|null $sampled_by
 * @property int|null $depth_from_cm
 * @property int|null $depth_to_cm
 * @property int|null $spots
 * @property string|null $lab_name
 * @property SoilTexture|null $texture
 * @property array<string, string>|null $field_check
 * @property string|null $notes
 * @property string|null $advice
 * @property string|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $changed_after_review_at
 * @property string|null $created_by
 * @property string|null $health_case_id
 * @property string|null $requested_by
 * @property Carbon|null $requested_at
 * @property Carbon|null $due_on
 * @property string|null $request_note
 * @property list<array{lng: float, lat: float}>|null $points
 * @property-read Collection<int, LabTestResult> $results
 */
class LabTest extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'kind', 'land_unit_id', 'irrigation_asset_id', 'crop_id', 'sampled_on', 'sampled_by',
        'depth_from_cm', 'depth_to_cm', 'spots', 'lab_name', 'texture', 'field_check', 'notes', 'advice',
        'reviewed_by', 'reviewed_at', 'changed_after_review_at', 'created_by',
        'health_case_id', 'requested_by', 'requested_at', 'due_on', 'request_note', 'points',
    ];

    protected static function booted(): void
    {
        static::deleted(fn (LabTest $test) => app(SampleRequests::class)->cancelTasks($test));
    }

    protected function casts(): array
    {
        return [
            'kind' => AnalysisKind::class,
            'texture' => SoilTexture::class,
            'field_check' => 'array',
            'sampled_on' => 'date',
            'requested_at' => 'datetime',
            'due_on' => 'date',
            'points' => 'array',
            'reviewed_at' => 'datetime',
            'changed_after_review_at' => 'datetime',
        ];
    }

    /** requested | awaiting_results | to_review | reviewed | changed_since_review */
    public function state(): string
    {
        return match (true) {
            $this->sampled_on === null => 'requested',
            $this->results->isEmpty() => 'awaiting_results',
            $this->reviewed_at === null => 'to_review',
            $this->changed_after_review_at !== null => 'changed_since_review',
            default => 'reviewed',
        };
    }

    /** Where the sample was taken: the water source, the area or the whole farm. */
    public function place(): string
    {
        return $this->kind === AnalysisKind::Water
            ? ($this->source->name ?? __('fields.water_source_unknown'))
            : ($this->landUnit->name ?? __('fields.whole_farm'));
    }

    /** @return HasMany<LabTestResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(LabTestResult::class);
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<LandUnit, $this> */
    public function landUnit(): BelongsTo
    {
        return $this->belongsTo(LandUnit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<IrrigationAsset, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(IrrigationAsset::class, 'irrigation_asset_id')->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<HealthCase, $this> */
    public function healthCase(): BelongsTo
    {
        return $this->belongsTo(HealthCase::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function sampler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sampled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
