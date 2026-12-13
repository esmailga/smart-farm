<?php

namespace Tests\Feature\Billing;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Tenancy\Models\Organization;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EntitlementsTest extends TestCase
{
    private Entitlements $entitlements;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->entitlements = app(Entitlements::class);
    }

    #[Test]
    public function a_farm_without_subscription_has_nothing(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());

        $this->assertFalse($this->entitlements->enabled($farm, FeatureCode::ReportsStandard));
        $this->assertSame(0, $this->entitlements->limit($farm, FeatureCode::DiseaseSpreadMaxDiseases));
    }

    #[Test]
    public function basic_package_includes_limited_analytics(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $this->subscribe($farm);

        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::ReportsStandard));
        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::FertilizerEffect));
        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::DiseaseSpread));
        $this->assertFalse($this->entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced));
        $this->assertFalse($this->entitlements->enabled($farm, FeatureCode::FertilizerEffectPlantLevel));
        $this->assertSame(2, $this->entitlements->limit($farm, FeatureCode::DiseaseSpreadMaxDiseases));
        $this->assertSame(3, $this->entitlements->limit($farm, FeatureCode::FertilizerEffectMaxProducts));
        $this->assertSame(2, $this->entitlements->limit($farm, FeatureCode::FertilizerEffectMaxSeasons));
        $this->assertTrue($this->entitlements->withinLimit($farm, FeatureCode::DiseaseSpreadMaxDiseases, 2));
        $this->assertFalse($this->entitlements->withinLimit($farm, FeatureCode::DiseaseSpreadMaxDiseases, 3));
    }

    #[Test]
    public function the_advanced_analytics_addon_raises_limits(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $this->subscribe($farm, addonCodes: ['advanced_analytics']);

        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced));
        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::FertilizerEffectPlantLevel));
        $this->assertNull($this->entitlements->limit($farm, FeatureCode::DiseaseSpreadMaxDiseases));
        $this->assertNull($this->entitlements->limit($farm, FeatureCode::FertilizerEffectMaxProducts));
        $this->assertTrue($this->entitlements->withinLimit($farm, FeatureCode::DiseaseSpreadMaxDiseases, 500));
        // Package features are kept.
        $this->assertTrue($this->entitlements->enabled($farm, FeatureCode::ReportsStandard));
    }

    #[Test]
    public function an_expired_addon_does_not_count(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $subscription = $this->subscribe($farm, addonCodes: ['advanced_analytics']);
        $subscription->addons()->updateExistingPivot($subscription->addons->first()->id, ['ends_at' => now()->subDay()]);

        $this->assertFalse($this->entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced));
        $this->assertSame(2, $this->entitlements->limit($farm, FeatureCode::DiseaseSpreadMaxDiseases));
    }

    #[Test]
    public function only_current_subscriptions_grant_features(): void
    {
        $organization = Organization::factory()->create();
        $cases = [
            'pending' => [['status' => SubscriptionStatus::Pending], false],
            'expired by date' => [['ends_at' => now()->subMinute()], false],
            'expired status' => [['status' => SubscriptionStatus::Expired], false],
            'cancelled' => [['status' => SubscriptionStatus::Cancelled], false],
            'not started' => [['starts_at' => now()->addDay()], false],
            'grace' => [['status' => SubscriptionStatus::Grace, 'ends_at' => now()->subDay(), 'grace_ends_at' => now()->addDays(3)], true],
            'grace over' => [['status' => SubscriptionStatus::Grace, 'ends_at' => now()->subDays(9), 'grace_ends_at' => now()->subDay()], false],
            'trial' => [['status' => SubscriptionStatus::Trial, 'ends_at' => null, 'trial_ends_at' => now()->addWeek()], true],
            'trial over' => [['status' => SubscriptionStatus::Trial, 'ends_at' => null, 'trial_ends_at' => now()->subDay()], false],
        ];

        foreach ($cases as $name => [$attributes, $expected]) {
            $farm = $this->farmFor($organization);
            $this->subscribe($farm, attributes: $attributes);

            $this->assertSame($expected, $this->entitlements->enabled($farm, FeatureCode::ReportsStandard), $name);
        }
    }

    #[Test]
    public function features_are_available_through_pennant(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $this->subscribe($farm);

        $this->assertTrue(Feature::for($farm)->active(FeatureCode::ReportsStandard->value));
        $this->assertFalse(Feature::for($farm)->active(FeatureCode::AnalyticsAdvanced->value));
    }
}
