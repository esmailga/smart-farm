<?php

namespace Tests\Feature\Billing;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Notifications\SubscriptionEnding;
use App\Domains\Billing\Notifications\SubscriptionLapsed;
use App\Domains\Billing\Services\BillingSettings;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Billing\Services\Trials;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Pages\BillingSettingsPage;
use App\Filament\Admin\Resources\InvoiceResource\Pages\ViewInvoice as AdminViewInvoice;
use App\Filament\Admin\Resources\PaymentSubmissionResource\Pages\ListPaymentSubmissions;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\InvoiceResource\Pages\ViewInvoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Farms\MapApiTest;
use Tests\TestCase;

/** Free trials, reminders, the grace period, read-only farms and the billing screens. */
class BillingLifecycleTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedReferenceData();
        Notification::fake();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization, ['name' => 'مزرعة الجبل']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->admin = User::factory()->platformAdmin()->create();
        Package::query()->where('code', 'basic')->update(['price_monthly' => 30000, 'price_yearly' => 300000]);
    }

    private function enterPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('org'));
        Filament::setTenant($this->organization);
        tenancy()->initialize($this->organization);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->organization->id);
    }

    private function expire(): Subscription
    {
        $subscription = $this->subscribe($this->farm, attributes: [
            'status' => SubscriptionStatus::Expired, 'starts_at' => now()->subMonths(2), 'ends_at' => now()->subMonth(),
        ]);
        $subscription->forceFill(['approved_at' => now()->subMonths(2)])->save();

        return $subscription;
    }

    #[Test]
    public function a_new_farm_gets_one_free_trial_with_every_add_on(): void
    {
        $subscription = app(Trials::class)->start($this->farm);

        $this->assertSame(SubscriptionStatus::Trial, $subscription->status);
        $this->assertTrue($subscription->trial_ends_at->isSameDay(now()->addDays(30)));
        $this->assertNotNull($this->farm->refresh()->trial_used_at);
        $this->assertSame(Addon::query()->where('is_active', true)->count(), $subscription->addons()->count());
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::AgriDoctor));
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::SatelliteImagery));

        $this->expectException(ValidationException::class);
        app(Trials::class)->start($this->farm);
    }

    #[Test]
    public function only_the_platform_admin_can_give_a_farm_another_trial_and_its_length_is_a_setting(): void
    {
        app(BillingSettings::class)->save(['trial_days' => 14]);
        app(Trials::class)->start($this->farm);

        $again = app(Trials::class)->start($this->farm->refresh(), $this->admin, 10);

        $this->assertTrue($again->trial_ends_at->isSameDay(now()->addDays(10)));
        $this->assertSame(1, Subscription::query()->where('farm_id', $this->farm->id)->where('status', SubscriptionStatus::Trial->value)->count());

        $other = $this->farmFor($this->organization);
        $this->assertTrue(app(Trials::class)->start($other)->trial_ends_at->isSameDay(now()->addDays(14)));
    }

    #[Test]
    public function the_hourly_check_gives_farms_without_a_plan_their_trial(): void
    {
        $this->artisan('billing:check')->assertSuccessful();

        $this->assertSame(SubscriptionStatus::Trial, Subscription::query()->where('farm_id', $this->farm->id)->value('status'));
        $this->artisan('billing:check')->assertSuccessful();
        $this->assertSame(1, Subscription::query()->where('farm_id', $this->farm->id)->count());
    }

    #[Test]
    public function owners_are_reminded_once_at_each_step_before_the_end_date(): void
    {
        $this->freezeTime();
        $this->subscribe($this->farm, attributes: ['ends_at' => now()->addDays(20)]);

        $this->artisan('billing:check');
        Notification::assertNothingSentTo($this->owner);

        $this->travel(7)->days(); // 13 days left
        $this->artisan('billing:check');
        $this->artisan('billing:check');
        Notification::assertSentToTimes($this->owner, SubscriptionEnding::class, 1);

        $this->travel(7)->days(); // 6 days left
        $this->artisan('billing:check');
        Notification::assertSentToTimes($this->owner, SubscriptionEnding::class, 2);
        Notification::assertSentTo($this->owner, SubscriptionEnding::class, fn (SubscriptionEnding $n) => $n->days === 6);
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_reminder_reads_in_the_owners_language(string $locale): void
    {
        $this->owner->forceFill(['locale' => $locale])->save();
        $subscription = $this->subscribe($this->farm, attributes: ['ends_at' => now()->addDays(5)]);
        $message = (new SubscriptionEnding($subscription->id, 5))->toDatabase($this->owner->fresh());

        $this->assertStringContainsString('مزرعة الجبل', $message['title']);
        $this->assertStringContainsString($locale === 'ar' ? 'بعد 5 أيام' : 'in 5 days', $message['title']);
        $mail = (new SubscriptionEnding($subscription->id, 5))->toMail($this->owner->fresh());
        $this->assertSame($message['title'], $mail->subject);
    }

    #[Test]
    public function after_the_end_date_comes_the_grace_period_then_read_only(): void
    {
        $this->freezeTime();
        app(BillingSettings::class)->save(['grace_days' => 7]);
        $subscription = $this->subscribe($this->farm, addonCodes: ['fruit_tracking'], attributes: ['ends_at' => now()->addDay()]);

        $this->travel(2)->days();
        $this->artisan('billing:check');
        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Grace, $subscription->status);
        $this->assertTrue($subscription->grace_ends_at->equalTo($subscription->ends_at->copy()->addDays(7)));
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::FruitTracking), 'everything works during grace');
        $this->assertFalse(app(FarmBillingStatus::class)->isReadOnly($this->farm));
        Notification::assertSentTo($this->owner, SubscriptionLapsed::class);

        $this->travel(7)->days();
        $this->artisan('billing:check');
        $this->assertSame(SubscriptionStatus::Expired, $subscription->refresh()->status);
        $this->assertTrue(app(FarmBillingStatus::class)->isReadOnly($this->farm));
        Notification::assertSentToTimes($this->owner, SubscriptionLapsed::class, 2);
    }

    #[Test]
    public function an_ended_trial_is_not_renewed_but_a_plan_is_chosen(): void
    {
        $this->subscribe($this->farm, attributes: [
            'status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(40), 'trial_ends_at' => now()->subDays(10), 'ends_at' => now()->subDays(10),
        ]);
        $billing = app(SubscriptionBilling::class);

        $this->assertTrue(app(FarmBillingStatus::class)->isReadOnly($this->farm));
        $this->assertNull($billing->lastPaidSubscription($this->farm));
        $invoice = $billing->order($this->farm, Package::query()->where('code', 'basic')->firstOrFail(), [], BillingCycle::Monthly, $this->owner);
        $this->assertSame(InvoiceKind::New, $invoice->kind);
    }

    #[Test]
    public function a_read_only_farm_can_be_viewed_but_not_changed(): void
    {
        $this->expire();
        $this->actingAs($this->owner);

        $this->get("/farms/{$this->farm->id}/map")->assertOk()
            ->assertInertia(fn ($page) => $page->where('farmBilling.read_only', true)->where('farmBilling.state', 'expired'));
        $this->postJson("/farms/{$this->farm->id}/land-units", ['type' => 'field', 'name' => 'F', 'geometry' => MapApiTest::square()])
            ->assertUnprocessable()->assertJsonValidationErrors('farm');
        $this->assertFalse($this->owner->can('update', $this->farm));
        $this->assertTrue($this->owner->can('view', $this->farm));

        tenancy()->initialize($this->organization);
        $this->expectException(ValidationException::class);
        LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'F']);
    }

    #[Test]
    public function renewing_makes_the_farm_writable_again_and_background_jobs_keep_running(): void
    {
        Storage::fake((string) config('filesystems.default'));
        $subscription = $this->expire();

        // Jobs run without a signed-in person.
        tenancy()->initialize($this->organization);
        $unit = LandUnit::query()->create(['farm_id' => $this->farm->id, 'type' => 'field', 'name' => 'F']);
        $this->assertNotNull($unit->id);
        tenancy()->end();

        $invoice = app(SubscriptionBilling::class)->renew($this->farm, $this->owner);
        $payment = app(Payments::class)->submit($invoice, [
            'amount' => $invoice->total, 'method' => 'exchange_office', 'reference' => 'K-77', 'paid_on' => now()->toDateString(),
        ], $this->owner, UploadedFile::fake()->image('r.jpg'));
        app(Payments::class)->approve($payment, $this->admin);

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertFalse(app(FarmBillingStatus::class)->isReadOnly($this->farm));
        $this->actingAs($this->owner)->postJson("/farms/{$this->farm->id}/land-units", ['type' => 'field', 'name' => 'G', 'geometry' => MapApiTest::square()])
            ->assertCreated();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_owner_chooses_a_plan_and_records_a_payment_on_the_billing_screens(string $locale): void
    {
        Storage::fake((string) config('filesystems.default'));
        app(BillingSettings::class)->save(['payment_instructions' => ['ar' => 'حساب بنك الكريمي 12345', 'en' => 'Kuraimi Bank account 12345']]);
        app()->setLocale($locale);
        $this->enterPanel($this->owner);

        Livewire::test(Billing::class)
            ->assertSee($locale === 'ar' ? 'حساب بنك الكريمي 12345' : 'Kuraimi Bank account 12345')
            ->assertSee('مزرعة الجبل')
            ->callTableAction('choose', $this->farm, [
                'package_id' => Package::query()->where('code', 'basic')->value('id'),
                'addon_ids' => [Addon::query()->where('code', 'fruit_tracking')->value('id')],
                'billing_cycle' => BillingCycle::Monthly->value,
            ])
            ->assertHasNoTableActionErrors();

        $invoice = Invoice::query()->where('farm_id', $this->farm->id)->firstOrFail();
        Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
            ->assertSee($invoice->number)
            ->callAction('pay', ['amount' => 30000, 'method' => 'bank_transfer', 'reference' => 'T-1', 'paid_on' => now()->toDateString(), 'receipt' => [UploadedFile::fake()->image('r.jpg')]])
            ->assertHasNoActionErrors();

        $this->assertSame(1, $invoice->payments()->count());
        $this->assertNotNull($invoice->payments()->value('receipt_path'));
    }

    #[Test]
    public function workers_cannot_open_billing(): void
    {
        $worker = $this->memberOf($this->organization, Role::Worker);
        $this->enterPanel($worker);

        $this->assertFalse(Billing::canAccess());
        $this->get(Billing::getUrl())->assertForbidden();
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_admin_reviews_payments_and_edits_the_billing_settings(string $locale): void
    {
        app()->setLocale($locale);
        $invoice = app(SubscriptionBilling::class)->order(
            $this->farm, Package::query()->where('code', 'basic')->firstOrFail(), [], BillingCycle::Monthly, $this->owner,
        );
        $payment = app(Payments::class)->submit($invoice, ['amount' => 30000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->owner);

        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListPaymentSubmissions::class)
            ->assertSee($invoice->number)
            ->callTableAction('approve', $payment, ['approved_amount' => 30000])
            ->assertHasNoTableActionErrors();
        $this->assertSame(SubscriptionStatus::Active, $invoice->subscription->refresh()->status);

        Livewire::test(AdminViewInvoice::class, ['record' => $invoice->id])->assertSee($invoice->number);

        Livewire::test(BillingSettingsPage::class)
            ->fillForm(['trial_days' => 21, 'grace_days' => 3, 'reminder_days' => ['10', '2'], 'payment_instructions' => ['ar' => 'نقدًا في المكتب', 'en' => 'Cash at the office']])
            ->call('save')
            ->assertHasNoFormErrors();
        $settings = app(BillingSettings::class);
        $this->assertSame(21, (new BillingSettings)->trialDays());
        $this->assertSame([10, 2], (new BillingSettings)->reminderDays());
        $this->assertSame('Cash at the office', (new BillingSettings)->paymentInstructionsIn('en'));
        unset($settings);
    }

    #[Test]
    public function only_people_who_can_pay_read_about_the_subscription(): void
    {
        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->farm->users()->attach($supervisor->id, ['id' => (string) Str::uuid7()]);
        $this->expire();

        $this->actingAs($supervisor)->get("/farms/{$this->farm->id}/map")->assertOk()
            ->assertInertia(fn ($page) => $page->where('farmBilling.read_only', true)->where('farmBilling.message', __('billing.banner.view_only'))->where('farmBilling.url', null));
        $this->actingAs($supervisor)->get("/org/{$this->organization->slug}")->assertOk()->assertDontSee(__('billing.banner.renew'));
        $this->actingAs($this->owner)->get("/org/{$this->organization->slug}")->assertOk()->assertSee(__('billing.banner.renew'));
    }
}
