<?php

namespace App\Domains\Farms\Models;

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
 * A note, with optional photos, that someone added to a plant's history.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $plant_id
 * @property Carbon $observed_on
 * @property string|null $body
 * @property string|null $created_by
 */
class PlantNote extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = ['organization_id', 'farm_id', 'plant_id', 'observed_on', 'body', 'created_by'];

    protected function casts(): array
    {
        return ['observed_on' => 'date'];
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    /** @return HasMany<PlantNotePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(PlantNotePhoto::class)->orderBy('created_at');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
