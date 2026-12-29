<?php

namespace Database\Seeders;

use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Farms\Services\GridGenerator;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Local development data only (never runs in production):
 *   admin@example.test / password  -> platform administrator
 *   owner@example.test / password  -> owner of the "demo-farm" organization
 *   doctor@example.test / password -> agricultural doctor the platform provides to the demo farm
 *   engineer@example.test / password -> agricultural engineer the platform provides to the demo farm
 * plus a demo field with two blocks and an orchard grid on the farm map.
 */
class DemoSeeder extends Seeder
{
    public function run(AccessManager $access): void
    {
        $admin = User::query()->firstOrCreate(['email' => 'admin@example.test'], [
            'name' => 'Platform Admin', 'password' => 'password', 'locale' => 'ar',
        ]);
        $admin->forceFill(['is_platform_admin' => true])->save();

        $organization = Organization::query()->firstOrCreate(['slug' => 'demo-farm'], [
            'name' => 'مزارع التجربة', 'default_locale' => 'ar',
        ]);

        $owner = User::query()->firstOrCreate(['email' => 'owner@example.test'], [
            'name' => 'مالك المزرعة', 'password' => 'password', 'locale' => 'ar',
        ]);
        $owner->organizations()->syncWithoutDetaching([$organization->id => ['membership_type' => 'member', 'status' => 'active']]);
        $owner->forceFill(['current_organization_id' => $organization->id])->save();
        $access->assignRole($owner, $organization, Role::OrgOwner);

        $farm = Farm::query()->withoutGlobalScopes()->firstOrCreate(
            ['organization_id' => $organization->id, 'code' => 'DEMO-1'],
            ['name' => 'المزرعة الرئيسية', 'timezone' => 'Asia/Aden', 'area_m2' => 50000],
        );

        $this->seedMap($farm);
        $this->subscribe($farm);

        $doctor = User::query()->firstOrCreate(['email' => 'doctor@example.test'], [
            'name' => 'م. المهندس الوقائي', 'password' => 'password', 'locale' => 'ar',
        ]);
        $this->provide($doctor, ProfessionalType::Doctor, $organization, $admin);
        $doctor->forceFill(['current_organization_id' => $organization->id])->save();
        $access->assignRole($doctor, $organization, Role::AgriDoctor);
        $farm->users()->syncWithoutDetaching([$doctor->id => ['id' => (string) Str::uuid7()]]);

        $engineer = User::query()->firstOrCreate(['email' => 'engineer@example.test'], [
            'name' => 'م. المهندس الزراعي', 'password' => 'password', 'locale' => 'ar',
        ]);
        $this->provide($engineer, ProfessionalType::Engineer, $organization, $admin);
        $engineer->forceFill(['current_organization_id' => $organization->id])->save();
        $access->assignRole($engineer, $organization, Role::AgriEngineer);
        $farm->users()->syncWithoutDetaching([$engineer->id => ['id' => (string) Str::uuid7()]]);
    }

    /** The doctor and engineer panels open only for people the platform vetted and provided. */
    private function provide(User $user, ProfessionalType $type, Organization $organization, User $admin): void
    {
        $professional = VettedProfessional::query()->firstOrCreate(['user_id' => $user->id], [
            'type' => $type, 'status' => ProfessionalStatus::Active, 'permissions' => VettedProfessional::defaultPermissions($type),
            'vetted_by' => $admin->id, 'vetted_at' => now(),
        ]);
        $user->organizations()->syncWithoutDetaching([$organization->id => [
            'membership_type' => 'consultant', 'status' => 'active', 'vetted_professional_id' => $professional->id,
        ]]);
    }

    /** Basic package with the Agricultural doctor, Agricultural engineer and Fruit tracking add-ons, so every module can be tried. */
    private function subscribe(Farm $farm): void
    {
        if (Subscription::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->exists()) {
            return;
        }
        $subscription = Subscription::query()->withoutGlobalScopes()->create([
            'organization_id' => $farm->organization_id,
            'farm_id' => $farm->id,
            'package_id' => Package::query()->where('code', 'basic')->value('id'),
            'status' => SubscriptionStatus::Active,
            'starts_at' => now()->startOfDay(),
            'ends_at' => now()->addYear(),
        ]);
        foreach (['agri_doctor', 'agri_engineer', 'fruit_tracking'] as $addon) {
            $subscription->addons()->attach(Addon::query()->where('code', $addon)->value('id'), ['id' => (string) Str::uuid7()]);
        }
    }

    /** A field with two blocks near Sana'a; the first block is planted as an orchard grid. */
    private function seedMap(Farm $farm): void
    {
        if (LandUnit::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->exists()) {
            return;
        }

        $geo = app(GeoJson::class);
        $rect = fn (float $lon, float $lat, float $dLon, float $dLat) => $geo->toGeometry(['type' => 'Polygon', 'coordinates' => [[
            [$lon, $lat], [$lon + $dLon, $lat], [$lon + $dLon, $lat + $dLat], [$lon, $lat + $dLat],
        ]]], ['Polygon']);

        $base = ['organization_id' => $farm->organization_id, 'farm_id' => $farm->id];
        $field = LandUnit::query()->create([...$base, 'type' => LandUnitType::Field, 'name' => 'الحقل الشمالي', 'code' => 'F1',
            'geometry' => $rect(44.2000, 15.3500, 0.0030, 0.0018)]);
        $blockA = LandUnit::query()->create([...$base, 'type' => LandUnitType::Block, 'name' => 'قطعة المانجو', 'code' => 'B1', 'parent_id' => $field->id,
            'geometry' => $rect(44.2002, 15.3502, 0.0012, 0.0014)]);
        LandUnit::query()->create([...$base, 'type' => LandUnitType::Block, 'name' => 'قطعة الرمان', 'code' => 'B2', 'parent_id' => $field->id,
            'geometry' => $rect(44.2016, 15.3502, 0.0012, 0.0014)]);

        $polygon = app(MapPresenter::class)->geometry($blockA->geometry);
        $points = app(GridGenerator::class)->generate($polygon['coordinates'], 8, 6, 0, 3);
        app(PlantPlacement::class)->insert($farm, array_map(fn (array $p) => [...$p, 'land_unit_id' => $blockA->id], $points), 'seed');
    }
}
