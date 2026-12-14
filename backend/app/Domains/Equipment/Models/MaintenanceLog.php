<?php

namespace App\Domains\Equipment\Models;

use App\Domains\Equipment\Enums\MaintenanceKind;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A service, repair or inspection. Parts and fuel used come out of stock.
 *
 * @property string $id
 * @property string $equipment_id
 * @property MaintenanceKind $kind
 * @property Carbon $performed_on
 * @property string|null $hours
 * @property bool $resets_service
 * @property string $labor_cost
 * @property string $parts_cost
 * @property string $total_cost
 * @property string $currency
 * @property-read Equipment $equipment
 */
class MaintenanceLog extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = [
        'organization_id', 'equipment_id', 'kind', 'performed_on', 'hours', 'resets_service', 'performed_by',
        'description', 'labor_cost', 'parts_cost', 'total_cost', 'currency', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'kind' => MaintenanceKind::class,
            'performed_on' => 'date',
            'hours' => 'decimal:1',
            'resets_service' => 'boolean',
            'labor_cost' => 'decimal:2',
            'parts_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Equipment, $this> */
    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    /** @return HasMany<MaintenancePart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(MaintenancePart::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
