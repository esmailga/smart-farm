<?php

namespace App\Domains\Equipment\Models;

use App\Domains\Equipment\Enums\EquipmentStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A machine or tool, on one farm or shared by the organization (farm_id null).
 *
 * Machines that track engine hours have a service interval set by the organization.
 * Service is due when the hours since the last service reach the interval; a reminder
 * goes out remind_before_hours earlier.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $farm_id
 * @property string $equipment_type_id
 * @property string $name
 * @property string|null $code
 * @property EquipmentStatus $status
 * @property bool $tracks_hours
 * @property string $current_hours
 * @property string|null $service_interval_hours
 * @property string $remind_before_hours
 * @property string $last_service_hours
 * @property string|null $reminded_for_hours
 * @property string|null $purchase_cost
 * @property-read EquipmentType $type
 * @property-read Farm|null $farm
 */
class Equipment extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $table = 'equipment';

    protected $fillable = [
        'organization_id', 'farm_id', 'equipment_type_id', 'name', 'code', 'make', 'model', 'serial_number', 'year',
        'purchased_on', 'purchase_cost', 'status', 'tracks_hours', 'current_hours', 'service_interval_hours',
        'remind_before_hours', 'last_service_hours', 'notes',
    ];

    protected $attributes = [
        'status' => 'active', 'tracks_hours' => false, 'current_hours' => 0, 'remind_before_hours' => 0, 'last_service_hours' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => EquipmentStatus::class,
            'tracks_hours' => 'boolean',
            'purchased_on' => 'date',
            'year' => 'integer',
            'purchase_cost' => 'decimal:2',
            'current_hours' => 'decimal:1',
            'service_interval_hours' => 'decimal:1',
            'remind_before_hours' => 'decimal:1',
            'last_service_hours' => 'decimal:1',
            'reminded_for_hours' => 'decimal:1',
        ];
    }

    /** @return BelongsTo<EquipmentType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class, 'equipment_type_id');
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    /** @return HasMany<EquipmentHourReading, $this> */
    public function readings(): HasMany
    {
        return $this->hasMany(EquipmentHourReading::class);
    }

    /** @return HasMany<MaintenanceLog, $this> */
    public function maintenance(): HasMany
    {
        return $this->hasMany(MaintenanceLog::class);
    }

    /** Engine hours at which the next service is due, or null when hours are not tracked. */
    public function nextServiceAt(): ?float
    {
        if (! $this->tracks_hours || ! (float) $this->service_interval_hours) {
            return null;
        }

        return (float) $this->last_service_hours + (float) $this->service_interval_hours;
    }

    /** Hours left until service; negative when overdue. */
    public function hoursUntilService(): ?float
    {
        $next = $this->nextServiceAt();

        return $next === null ? null : round($next - (float) $this->current_hours, 1);
    }

    public function needsServiceReminder(): bool
    {
        $left = $this->hoursUntilService();

        return $left !== null
            && $this->status !== EquipmentStatus::Retired
            && $left <= (float) $this->remind_before_hours
            && (float) $this->reminded_for_hours !== $this->nextServiceAt();
    }

    /** Only machines in this scope show up on a farm: its own and the organization's shared ones. */
    public function scopeForFarm($query, string $farmId): void
    {
        $query->where(fn ($q) => $q->where('farm_id', $farmId)->orWhereNull('farm_id'));
    }
}
