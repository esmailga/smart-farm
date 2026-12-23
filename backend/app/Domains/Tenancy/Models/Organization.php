<?php

namespace App\Domains\Tenancy\Models;

use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Reference\Models\UnitOverride;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Database\Factories\OrganizationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Models\Tenant;

/**
 * The tenant: a customer account owning one or many farms.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $default_locale
 * @property string $timezone
 * @property string $country_code
 * @property string $currency
 * @property bool $is_active
 */
class Organization extends Tenant
{
    /** @use HasFactory<OrganizationFactory> */
    use HasFactory;

    use HasSyncVersion;
    use LogsAllActivity;
    use SoftDeletes;

    protected $table = 'organizations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected static $modelsShouldPreventAccessingMissingAttributes = false;

    protected $casts = [
        'is_active' => 'boolean',
        'data' => 'array',
    ];

    /**
     * Real columns. Anything else would silently go into the `data` JSON column
     * (stancl/tenancy virtual column), so we keep the list explicit.
     *
     * @return list<string>
     */
    public static function getCustomColumns(): array
    {
        return [
            'id', 'name', 'slug', 'default_locale', 'timezone', 'country_code', 'currency',
            'phone', 'email', 'address', 'is_active', 'sync_version',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(Membership::class)
            ->withPivot(['id', 'membership_type', 'status', 'invited_by_id', 'expires_at'])
            ->withTimestamps();
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** @return HasMany<Farm, $this> */
    public function farms(): HasMany
    {
        return $this->hasMany(Farm::class);
    }

    /** @return HasMany<Season, $this> */
    public function seasons(): HasMany
    {
        return $this->hasMany(Season::class);
    }

    /** @return HasMany<UnitOverride, $this> */
    public function unitOverrides(): HasMany
    {
        return $this->hasMany(UnitOverride::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** The date at the organization now. */
    public function today(): CarbonImmutable
    {
        return LocalDay::in($this->timezone);
    }

    protected static function newFactory(): OrganizationFactory
    {
        return OrganizationFactory::new();
    }
}
