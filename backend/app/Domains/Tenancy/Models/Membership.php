<?php

namespace App\Domains\Tenancy\Models;

use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * A user's membership in an organization: staff member, or a doctor or engineer the
 * platform vetted and provided (vetted_professional_id), whose permissions are capped by
 * the platform's limit.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $user_id
 * @property MembershipType $membership_type
 * @property MembershipStatus $status
 * @property Carbon|null $expires_at
 * @property string|null $vetted_professional_id
 * @property-read VettedProfessional|null $professional
 */
class Membership extends Pivot
{
    use HasUuids;
    use LogsAllActivity;

    protected $table = 'organization_user';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $casts = [
        'membership_type' => MembershipType::class,
        'status' => MembershipStatus::class,
        'expires_at' => 'datetime',
    ];

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<VettedProfessional, $this> */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(VettedProfessional::class, 'vetted_professional_id');
    }

    /** Provided by the platform rather than added by the owner. */
    public function isProvided(): bool
    {
        return $this->vetted_professional_id !== null;
    }

    public function isUsable(): bool
    {
        return $this->status === MembershipStatus::Active
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /** @param Builder<Membership> $query */
    public function scopeUsable(Builder $query): void
    {
        $query->where('status', MembershipStatus::Active)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
