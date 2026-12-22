<?php

namespace App\Domains\Access\Models;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Tenancy\Models\Membership;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One permission the owner added to, or removed from, one member, on top of the member's
 * role. Tied to the membership, so it only counts in that organization.
 *
 * @property string $id
 * @property string $membership_id
 * @property string $organization_id
 * @property string $user_id
 * @property Permission $permission
 * @property PermissionEffect $effect
 * @property PermissionScope|null $scope
 * @property string|null $set_by
 */
class MembershipPermission extends Model
{
    use HasUuids;
    use LogsAllActivity;

    protected $fillable = ['membership_id', 'organization_id', 'user_id', 'permission', 'effect', 'scope', 'set_by'];

    protected function casts(): array
    {
        return [
            'permission' => Permission::class,
            'effect' => PermissionEffect::class,
            'scope' => PermissionScope::class,
        ];
    }

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
