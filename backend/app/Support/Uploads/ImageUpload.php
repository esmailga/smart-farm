<?php

namespace App\Support\Uploads;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Who uploaded which image and where, to notice one picture used in two places. For the
 * platform admin only: it covers all organizations.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string|null $farm_id
 * @property string|null $user_id
 * @property ImageUse $use
 * @property string $place the record it belongs to; the same picture may be sent there again
 * @property string $disk
 * @property string $path
 * @property string $original_hash
 * @property string $hash
 * @property string|null $fingerprint
 * @property string|null $repeats_id the earlier upload with the same picture
 * @property Carbon $created_at
 */
class ImageUpload extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'user_id', 'use', 'place', 'disk', 'path', 'original_hash', 'hash', 'fingerprint', 'repeats_id',
    ];

    protected function casts(): array
    {
        return ['use' => ImageUse::class];
    }

    /** @return BelongsTo<self, $this> */
    public function repeats(): BelongsTo
    {
        return $this->belongsTo(self::class, 'repeats_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "Payment receipt · Organization · Farm" */
    public function summary(): string
    {
        return implode(' · ', array_filter([$this->use->getLabel(), $this->organization?->name, $this->farm?->name]));
    }
}
