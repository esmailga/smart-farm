<?php

namespace App\Domains\Harvest\Models;

use App\Domains\Farms\Models\Plant;
use App\Domains\Harvest\Enums\FruitStatus;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One fruit tagged on a sample plant and measured over time. Its tag code
 * (like "F7K2-M9QX") is unique in the organization and printed as a QR label.
 *
 * @property string $id
 * @property string $farm_id
 * @property string $plant_id
 * @property string $tag_code
 * @property string|null $position
 * @property Carbon|null $set_on
 * @property FruitStatus $status
 * @property Carbon|null $status_on
 * @property string|null $notes
 */
class Fruit extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'farm_id', 'plant_id', 'tag_code', 'position', 'set_on', 'status', 'status_on', 'notes', 'created_by',
    ];

    protected $attributes = ['status' => 'growing'];

    protected function casts(): array
    {
        return ['status' => FruitStatus::class, 'set_on' => 'date', 'status_on' => 'date'];
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class)->withTrashed();
    }

    /** @return HasMany<FruitMeasurement, $this> */
    public function measurements(): HasMany
    {
        return $this->hasMany(FruitMeasurement::class);
    }

    /** Address encoded in the fruit's QR label; the same scanner route as plant tags. */
    public function tagUrl(): string
    {
        return route('tags.show', ['code' => $this->tag_code]);
    }
}
