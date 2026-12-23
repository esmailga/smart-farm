<?php

namespace Tests;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Database\Seeders\AccessSeeder;
use Database\Seeders\BillingSeeder;
use Database\Seeders\CropCalendarSeeder;
use Database\Seeders\CropCatalogueSeeder;
use Database\Seeders\EquipmentTypeSeeder;
use Database\Seeders\HealthKnowledgeSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // From 9 PM UTC it is already tomorrow on a farm in Yemen, so "today" in a test would depend on
        // when it runs. Those hours count as noon instead; LocalDayTest covers the night.
        if (now()->hour >= 21) {
            $this->travelTo(now()->setTime(12, 0));
        }
    }

    /** Both interface languages; every UI test runs in each. */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    protected function seedReferenceData(): void
    {
        $this->seed([ReferenceDataSeeder::class, AccessSeeder::class, BillingSeeder::class, CropCatalogueSeeder::class, EquipmentTypeSeeder::class, CropCalendarSeeder::class, HealthKnowledgeSeeder::class]);
    }

    /**
     * A member with this role. Doctors and engineers are provided by the platform (vetted, with
     * a limit wide enough not to get in the way) unless $membership['provided'] is false.
     */
    protected function memberOf(Organization $organization, Role $role, array $attributes = [], array $membership = []): User
    {
        $provided = ($membership['provided'] ?? true) && ProfessionalType::forRole($role) !== null;
        unset($membership['provided']);
        $user = User::factory()->create($attributes);
        $user->organizations()->attach($organization->id, [
            'id' => (string) Str::uuid7(),
            'membership_type' => $provided ? 'consultant' : 'member',
            'status' => 'active',
            ...$membership,
        ]);
        app(AccessManager::class)->assignRole($user, $organization, $role);
        if ($provided) {
            $this->provide($user, $organization, ProfessionalType::forRole($role));
        }

        return $user->fresh();
    }

    /** Marks the user's membership as provided by the platform, vetting them first if needed. */
    protected function provide(User $user, Organization $organization, ?ProfessionalType $type = null, ?array $limit = null): VettedProfessional
    {
        $professional = VettedProfessional::query()->firstOrCreate(['user_id' => $user->id], [
            'type' => $type ?? ProfessionalType::Doctor,
            'status' => 'active',
            'permissions' => $limit ?? array_values(array_map(fn (Permission $p) => $p->value,
                array_filter(Permission::cases(), fn (Permission $p) => ! $p->isOwnerOnly()))),
            'vetted_at' => now(),
        ]);
        DB::table('organization_user')->where('organization_id', $organization->id)->where('user_id', $user->id)
            ->update(['vetted_professional_id' => $professional->id, 'membership_type' => 'consultant']);
        app(AccessManager::class)->flushChanges();

        return $professional;
    }

    protected function farmFor(Organization $organization, array $attributes = []): Farm
    {
        return Farm::factory()->create(['organization_id' => $organization->id, ...$attributes]);
    }

    protected function subscribe(Farm $farm, string $packageCode = 'basic', array $addonCodes = [], array $attributes = []): Subscription
    {
        $subscription = Subscription::query()->create([
            'organization_id' => $farm->organization_id,
            'farm_id' => $farm->id,
            'package_id' => Package::query()->where('code', $packageCode)->value('id'),
            'status' => SubscriptionStatus::Active,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            ...$attributes,
        ]);

        foreach ($addonCodes as $code) {
            $subscription->addons()->attach(Addon::query()->where('code', $code)->value('id'), [
                'id' => (string) Str::uuid7(),
            ]);
        }

        return $subscription;
    }

    protected function tearDown(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }
}
