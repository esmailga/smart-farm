<?php

namespace App\Domains\Fertilization\Models;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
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
 * A fertilization plan for one crop (optionally one variety) on one farm. It can be used as
 * soon as it is written; an agricultural doctor or engineer can approve it at any time, and
 * an approved plan that is changed afterwards is marked until it is approved again.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $crop_id
 * @property string|null $crop_variety_id
 * @property string|null $season_id
 * @property string $name
 * @property bool $is_active
 * @property bool $auto_tasks
 * @property string|null $notes
 * @property string|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $approval_note
 * @property Carbon|null $changed_after_approval_at
 * @property string|null $created_by
 */
class FertilizationPlan extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    /** Columns that record the approval itself; changing them is not a change to the plan. */
    public const APPROVAL_FIELDS = ['approved_by', 'approved_at', 'approval_note', 'changed_after_approval_at', 'updated_at', 'sync_version'];

    protected $fillable = [
        'organization_id', 'farm_id', 'crop_id', 'crop_variety_id', 'season_id', 'name', 'is_active', 'auto_tasks', 'notes',
        'approved_by', 'approved_at', 'approval_note', 'changed_after_approval_at', 'created_by',
    ];

    protected $attributes = ['is_active' => true, 'auto_tasks' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'auto_tasks' => 'boolean', 'approved_at' => 'datetime', 'changed_after_approval_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (FertilizationPlan $plan): void {
            $plan->created_by ??= auth()->id();
        });
        static::updating(function (FertilizationPlan $plan): void {
            $changed = array_diff(array_keys($plan->getDirty()), self::APPROVAL_FIELDS);
            if ($changed !== [] && $plan->getOriginal('approved_at') !== null && ! $plan->isDirty('approved_at')) {
                $plan->changed_after_approval_at = now();
            }
        });
    }

    /** Called when a line or amount of the plan changes. */
    public function markChanged(): void
    {
        if ($this->approved_at !== null && $this->changed_after_approval_at === null) {
            $this->forceFill(['changed_after_approval_at' => now()])->save();
        }
    }

    public function approve(User $user, ?string $note): void
    {
        $this->forceFill([
            'approved_by' => $user->id, 'approved_at' => now(), 'approval_note' => $note, 'changed_after_approval_at' => null,
        ])->save();
    }

    public function approvalState(): string
    {
        return match (true) {
            $this->approved_at === null => 'not_approved',
            $this->changed_after_approval_at !== null => 'changed',
            default => 'approved',
        };
    }

    /** @return HasMany<FertilizationPlanLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FertilizationPlanLine::class)->orderBy('sort');
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<Crop, $this> */
    public function crop(): BelongsTo
    {
        return $this->belongsTo(Crop::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<CropVariety, $this> */
    public function variety(): BelongsTo
    {
        return $this->belongsTo(CropVariety::class, 'crop_variety_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Season, $this> */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
