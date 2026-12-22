<?php

namespace App\Domains\Professionals\Models;

use App\Domains\Access\Enums\Permission;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Tenancy\Models\Membership;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A doctor or engineer the platform has vetted. The platform provides them to organizations,
 * and their permission limit is the most they may do in any of them: each owner can only
 * take permissions away from it.
 *
 * @property string $id
 * @property string $user_id
 * @property ProfessionalType $type
 * @property ProfessionalStatus $status
 * @property list<string> $permissions
 * @property string|null $region
 * @property list<string>|null $languages
 * @property string|null $specialties
 * @property string|null $notes
 * @property string|null $vetted_by
 * @property Carbon|null $vetted_at
 * @property Carbon|null $withdrawn_at
 * @property string|null $withdrawal_reason
 * @property-read User $user
 */
class VettedProfessional extends Model
{
    use HasUuids;
    use LogsAllActivity;

    protected $fillable = [
        'user_id', 'type', 'status', 'permissions', 'region', 'languages', 'specialties', 'notes',
        'vetted_by', 'vetted_at', 'withdrawn_at', 'withdrawal_reason',
    ];

    protected function casts(): array
    {
        return [
            'type' => ProfessionalType::class,
            'status' => ProfessionalStatus::class,
            'permissions' => 'array',
            'languages' => 'array',
            'vetted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'vetted_professional_id');
    }

    public function isActive(): bool
    {
        return $this->status === ProfessionalStatus::Active;
    }

    /** Whether the platform lets them hold this permission at all. */
    public function allows(Permission $permission): bool
    {
        return $this->isActive() && ! $permission->isOwnerOnly() && in_array($permission->value, $this->permissions ?? [], true);
    }

    /**
     * The starting limit for a new profile: what the role gives.
     *
     * @return list<string>
     */
    public static function defaultPermissions(ProfessionalType $type): array
    {
        return array_values(array_map(fn (Permission $p) => $p->value,
            array_filter($type->role()->permissions(), fn (Permission $p) => ! $p->isOwnerOnly())));
    }
}
