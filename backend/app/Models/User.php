<?php

namespace App\Models;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Notifications\ResetPassword;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Access\Services\AccessMemory;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Support\Concerns\LogsAllActivity;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $locale
 * @property string $timezone
 * @property bool $is_platform_admin
 * @property bool $is_active
 * @property string|null $current_organization_id
 */
class User extends Authenticatable implements FilamentUser, HasDefaultTenant, HasLocalePreference, HasTenants, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUuids, LogsAllActivity, Notifiable, PasskeyAuthenticatable, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'locale', 'timezone',
    ];

    /** Database defaults, so freshly created models have them without a reload. */
    protected $attributes = [
        'locale' => 'ar',
        'timezone' => 'Asia/Aden',
        'is_platform_admin' => false,
        'is_active' => true,
        'phone' => null,
        'current_organization_id' => null,
        'last_login_at' => null,
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->using(Membership::class)
            ->withPivot(['id', 'membership_type', 'vetted_professional_id', 'status', 'invited_by_id', 'expires_at'])
            ->withTimestamps();
    }

    /** @return BelongsToMany<Farm, $this> */
    public function farms(): BelongsToMany
    {
        return $this->belongsToMany(Farm::class)->withTimestamps();
    }

    /** @return BelongsTo<Organization, $this> */
    public function currentOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'current_organization_id');
    }

    /** Organizations this user can currently work in (active, non-expired memberships). */
    public function usableOrganizations(): BelongsToMany
    {
        return $this->organizations()
            ->where('organizations.is_active', true)
            ->wherePivot('status', 'active')
            ->where(fn ($q) => $q->whereNull('organization_user.expires_at')
                ->orWhere('organization_user.expires_at', '>', now()))
            // Someone the platform provided loses access everywhere once the platform withdraws them.
            ->where(fn ($q) => $q->whereNull('organization_user.vetted_professional_id')
                ->orWhereIn('organization_user.vetted_professional_id', VettedProfessional::query()
                    ->select('id')->where('status', ProfessionalStatus::Active->value)));
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'admin' => $this->is_platform_admin,
            'org' => app(AccessManager::class)->canAccessWeb($this), // per-organization access also checked in canAccessTenant() and RequireOrganizationPanel
            'doctor' => $this->doctorOrganizations()->isNotEmpty(),
            'engineer' => $this->engineerOrganizations()->isNotEmpty(),
            default => false,
        };
    }

    /** @return Collection<int, Organization> */
    public function getTenants(Panel $panel): Collection
    {
        return $this->roleOrganizations($panel) ?? $this->panelOrganizations();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        if (! $tenant instanceof Organization) {
            return false;
        }
        // A panel made for one role limits only the person using it. When it asks about somebody
        // else (such as who can be given a task), their own access to the organization counts.
        $organizations = auth()->id() === $this->getKey() ? $this->roleOrganizations(filament()->getCurrentPanel()) : null;
        if ($organizations !== null) {
            return $organizations->contains('id', $tenant->getKey());
        }

        return in_array($tenant->getKey(), app(AccessMemory::class)->remember("organizations|{$this->getKey()}",
            fn () => $this->usableOrganizations()->pluck('organizations.id')->all()), true);
    }

    /**
     * Organizations the platform provided this person to as an agricultural doctor, where
     * at least one of their farms has the Agricultural Doctor add-on. Staff the owner made
     * doctors themselves work in the organization panel only.
     *
     * @return Collection<int, Organization>
     */
    public function doctorOrganizations(): Collection
    {
        return $this->organizationsWorkingAs(Role::AgriDoctor, FeatureCode::AgriDoctor);
    }

    /**
     * The same for an agricultural engineer and the Agricultural Engineer add-on.
     *
     * @return Collection<int, Organization>
     */
    public function engineerOrganizations(): Collection
    {
        return $this->organizationsWorkingAs(Role::AgriEngineer, FeatureCode::AgriEngineer);
    }

    /** @return Collection<int, Organization> */
    private function organizationsWorkingAs(Role $role, FeatureCode $addOn): Collection
    {
        return app(AccessMemory::class)->remember("{$role->value}|{$this->getKey()}", fn () => $this->findOrganizationsWorkingAs($role, $addOn));
    }

    /** @return Collection<int, Organization> */
    private function findOrganizationsWorkingAs(Role $role, FeatureCode $addOn): Collection
    {
        return $this->usableOrganizations()->get()->filter(function (Organization $organization) use ($role, $addOn): bool {
            if (! app(AccessManager::class)->hasRole($this, $organization, $role)) {
                return false;
            }
            $professionalId = $organization->getRelationValue('pivot')?->getAttribute('vetted_professional_id');
            $professional = $professionalId ? VettedProfessional::query()->find($professionalId) : null;
            if ($professional === null || ! $professional->isActive() || $professional->type->role() !== $role) {
                return false;
            }
            $entitlements = app(Entitlements::class);

            // They work on the farms they are given (not via canAccessFarm, which asks this panel's tenants).
            $farmIds = $this->farms()->pluck('farms.id');

            return Farm::query()->withoutGlobalScopes()->where('organization_id', $organization->id)->whereNull('deleted_at')
                ->whereIn('id', $farmIds)->get()
                ->contains(fn (Farm $farm) => $entitlements->enabled($farm, $addOn));
        })->values();
    }

    /**
     * The organizations listed in a panel made for one role; null for every other panel.
     *
     * @return Collection<int, Organization>|null
     */
    private function roleOrganizations(?Panel $panel): ?Collection
    {
        return match ($panel?->getId()) {
            'doctor' => $this->doctorOrganizations(),
            'engineer' => $this->engineerOrganizations(),
            default => null,
        };
    }

    public function getDefaultTenant(Panel $panel): ?Model
    {
        $organizations = $this->roleOrganizations($panel);
        if ($organizations !== null) {
            return $organizations->firstWhere('id', $this->current_organization_id) ?? $organizations->first();
        }

        // Without any panel to open, their first organization's panel answers that it is not allowed.
        $organizations = $this->panelOrganizations();

        return $organizations->firstWhere('id', $this->current_organization_id) ?? $organizations->first() ?? $this->usableOrganizations()->first();
    }

    /** @return Collection<int, Organization> organizations whose own panel this person may open */
    private function panelOrganizations(): Collection
    {
        return $this->usableOrganizations()->get()->filter(fn (Organization $organization) => app(AccessManager::class)->opensPanel($this, $organization))->values();
    }

    /** Our own mail, in the person's language, instead of the framework's. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPassword($token));
    }

    /** Mail and notifications go out in the user's language. */
    public function preferredLocale(): string
    {
        return $this->locale ?: config('app.locale');
    }

    public function isRtl(): bool
    {
        return $this->locale === 'ar';
    }
}
