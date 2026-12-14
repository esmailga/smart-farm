<?php

namespace App\Domains\Equipment\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An engine hour meter reading.
 *
 * @property string $id
 * @property string $equipment_id
 * @property string $hours
 * @property Carbon $read_at
 */
class EquipmentHourReading extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['organization_id', 'equipment_id', 'hours', 'read_at', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['hours' => 'decimal:1', 'read_at' => 'datetime'];
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
