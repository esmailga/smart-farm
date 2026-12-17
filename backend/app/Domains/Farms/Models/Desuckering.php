<?php

namespace App\Domains\Farms\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A desuckering round on one mat: unwanted suckers cut out so the kept stems grow
 * bigger bunches.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $plant_id
 * @property Carbon $done_on
 * @property int|null $removed_count
 * @property string|null $notes
 * @property string|null $created_by
 */
class Desuckering extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = ['organization_id', 'farm_id', 'plant_id', 'done_on', 'removed_count', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['done_on' => 'date', 'removed_count' => 'integer'];
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
