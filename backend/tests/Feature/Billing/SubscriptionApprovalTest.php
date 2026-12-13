<?php

namespace Tests\Feature\Billing;

use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\SubscriptionApprover;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SubscriptionApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    #[Test]
    public function a_platform_admin_activates_a_pending_subscription(): void
    {
        $this->freezeTime();
        $admin = User::factory()->platformAdmin()->create();
        $farm = $this->farmFor(Organization::factory()->create());
        $subscription = $this->subscribe($farm, attributes: [
            'status' => SubscriptionStatus::Pending, 'starts_at' => null, 'ends_at' => null,
            'billing_cycle' => BillingCycle::Yearly,
        ]);
        $this->assertFalse(app(Entitlements::class)->enabled($farm, FeatureCode::ReportsStandard));

        app(SubscriptionApprover::class)->approve($subscription, $admin->fresh());

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->ends_at->equalTo(now()->startOfSecond()->addYear()));
        $this->assertSame($admin->id, $subscription->approved_by_id);
        $this->assertTrue(app(Entitlements::class)->enabled($farm, FeatureCode::ReportsStandard));
        $this->assertTrue(Activity::query()->where('event', 'approved')->where('subject_id', $subscription->id)->exists());
    }

    #[Test]
    public function only_platform_admins_can_approve(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $subscription = $this->subscribe($farm, attributes: ['status' => SubscriptionStatus::Pending]);

        $this->expectException(LogicException::class);

        app(SubscriptionApprover::class)->approve($subscription, User::factory()->create());
    }

    #[Test]
    public function an_active_subscription_cannot_be_approved_again(): void
    {
        $farm = $this->farmFor(Organization::factory()->create());
        $subscription = $this->subscribe($farm);

        $this->expectException(LogicException::class);

        app(SubscriptionApprover::class)->approve($subscription, User::factory()->platformAdmin()->create()->fresh());
    }
}
