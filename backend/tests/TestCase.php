<?php

namespace Tests;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;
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
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Both interface languages; every UI test runs in each. */
    public static function locales(): array
    {
        return ['Arabic' => ['ar'], 'English' => ['en']];
    }

    protected function seedReferenceData(): void
    {
        $this->seed([ReferenceDataSeeder::class, AccessSeeder::class, BillingSeeder::class, CropCatalogueSeeder::class, EquipmentTypeSeeder::class, CropCalendarSeeder::class, HealthKnowledgeSeeder::class]);
    }

    protected function memberOf(Organization $organization, Role $role, array $attributes = [], array $membership = []): User
    {
        $user = User::factory()->create($attributes);
        $user->organizations()->attach($organization->id, [
            'id' => (string) Str::uuid7(),
            'membership_type' => 'member',
            'status' => 'active',
            ...$membership,
        ]);
        app(AccessManager::class)->assignRole($user, $organization, $role);

        return $user->fresh();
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
