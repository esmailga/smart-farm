<?php

namespace App\Domains\Farms\Models;

use App\Domains\Farms\Enums\StemRemovalReason;
use App\Domains\Farms\Enums\StemRole;
use App\Domains\Farms\Enums\StemStage;
use App\Domains\Farms\Enums\SuckerType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One pseudostem of a banana mat (a plant whose crop grows in mats). It bears one
 * bunch and is then cut; the next stem of the mat moves up to take its place.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $plant_id
 * @property int $number
 * @property StemRole|null $role
 * @property SuckerType|null $sucker_type
 * @property Carbon|null $appeared_on
 * @property StemStage $stage
 * @property Carbon|null $bunch_emerged_on
 * @property int|null $hands
 * @property int|null $fingers
 * @property Carbon|null $harvested_on
 * @property string|null $bunch_weight_kg
 * @property string|null $harvest_id
 * @property Carbon|null $removed_on
 * @property StemRemovalReason|null $removal_reason
 * @property StemRole|null $previous_role
 * @property string|null $notes
 * @property string|null $created_by
 * @property-read Plant $plant
 */
class PlantStem extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'plant_id', 'number', 'role', 'sucker_type', 'appeared_on', 'stage',
        'bunch_emerged_on', 'hands', 'fingers', 'harvested_on', 'bunch_weight_kg', 'harvest_id',
        'removed_on', 'removal_reason', 'previous_role', 'notes', 'created_by',
    ];

    protected $attributes = [
        'stage' => 'growing',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'role' => StemRole::class,
            'previous_role' => StemRole::class,
            'sucker_type' => SuckerType::class,
            'stage' => StemStage::class,
            'removal_reason' => StemRemovalReason::class,
            'appeared_on' => 'date',
            'bunch_emerged_on' => 'date',
            'harvested_on' => 'date',
            'removed_on' => 'date',
            'hands' => 'integer',
            'fingers' => 'integer',
            'bunch_weight_kg' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    /** @return BelongsTo<Harvest, $this> */
    public function harvest(): BelongsTo
    {
        return $this->belongsTo(Harvest::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Stems still standing on their mat.
     *
     * @param  Builder<PlantStem>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->whereNull('removed_on');
    }

    public function isStanding(): bool
    {
        return $this->removed_on === null;
    }

    /** "Stem 3 · Mother" in the user's language. */
    public function label(): string
    {
        $name = __('messages.stem_number', ['number' => $this->number]);

        return $this->role ? $name.' · '.$this->role->getLabel() : $name;
    }
}
