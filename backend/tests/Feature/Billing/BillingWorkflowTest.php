<?php

namespace Tests\Feature\Billing;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\BillingCycle;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\InvoiceKind;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Notifications\InvoicePaid;
use App\Domains\Billing\Notifications\PaymentReviewed;
use App\Domains\Billing\Notifications\PaymentSubmitted;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\Payments;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Ordering a plan, invoices, manual payments, renewals and plan changes. All in YER. */
class BillingWorkflowTest extends TestCase
{
    private Organization $organization;

    private Farm $farm;

    private User $owner;

    private User $admin;

    private Package $basic;

    private Package $pro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Storage::fake((string) config('filesystems.default'));
        Notification::fake();
        $this->organization = Organization::factory()->create();
        $this->farm = $this->farmFor($this->organization, ['name' => 'مزرعة الوادي']);
        $this->owner = $this->memberOf($this->organization, Role::OrgOwner);
        $this->admin = User::factory()->platformAdmin()->create();
        $this->basic = Package::query()->where('code', 'basic')->firstOrFail();
        $this->basic->forceFill(['price_monthly' => 30000, 'price_yearly' => 300000])->save();
        $this->pro = Package::query()->create([
            'code' => 'pro', 'name_translations' => ['ar' => 'الاحترافية', 'en' => 'Pro'],
            'price_monthly' => 60000, 'price_yearly' => 600000, 'sort' => 2,
        ])->refresh();
        Addon::query()->where('code', 'fruit_tracking')->update(['price_monthly' => 9000, 'price_yearly' => 90000]);
        Addon::query()->where('code', 'agri_doctor')->update(['price_monthly' => 15000, 'price_yearly' => 150000]);
    }

    private function billing(): SubscriptionBilling
    {
        return app(SubscriptionBilling::class);
    }

    private function addon(string $code): Addon
    {
        return Addon::query()->where('code', $code)->firstOrFail();
    }

    private function pay(Invoice $invoice, ?string $amount = null): void
    {
        $payment = app(Payments::class)->submit($invoice, [
            'amount' => $amount ?? $invoice->balance(), 'method' => 'bank_transfer', 'reference' => 'TRX-1', 'paid_on' => now()->toDateString(),
        ], $this->owner, UploadedFile::fake()->image('receipt.jpg'));
        app(Payments::class)->approve($payment, $this->admin);
    }

    #[Test]
    public function an_owner_orders_a_plan_and_gets_a_numbered_invoice_in_rials(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [$this->addon('fruit_tracking')->id], BillingCycle::Monthly, $this->owner);

        $this->assertMatchesRegularExpression('/^INV-\d{4}-00001$/', $invoice->number);
        $this->assertSame(InvoiceKind::New, $invoice->kind);
        $this->assertSame('YER', $invoice->currency);
        $this->assertEquals(39000, (float) $invoice->total);
        $this->assertCount(2, $invoice->lines);
        $this->assertSame('Fruit Tracking (Monthly)', $invoice->lines[1]->label('en'));
        $this->assertSame(SubscriptionStatus::Pending, $invoice->subscription->status);
        $this->assertNull($invoice->period_starts_at, 'a new subscription starts when the payment is approved');
        $this->assertFalse(app(Entitlements::class)->enabled($this->farm, FeatureCode::FruitTracking));

        $second = $this->billing()->nextNumber();
        $this->assertStringEndsWith('-00002', $second);
    }

    #[Test]
    public function a_farm_has_only_one_open_invoice_and_cancelling_it_cancels_the_order(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);

        try {
            $this->billing()->order($this->farm, $this->pro, [], BillingCycle::Monthly, $this->owner);
            $this->fail('A second open invoice was issued.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($invoice->number, collect($e->errors())->flatten()->first());
        }

        $this->billing()->cancel($invoice, $this->owner);
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->refresh()->status);
        $this->assertSame(SubscriptionStatus::Cancelled, $invoice->subscription->status);
        $this->assertNotNull($this->billing()->order($this->farm, $this->pro, [], BillingCycle::Monthly, $this->owner));
    }

    #[Test]
    public function a_payment_needs_a_receipt_photo_unless_it_was_cash(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $data = ['amount' => 30000, 'method' => 'bank_transfer', 'paid_on' => now()->toDateString()];

        $this->expectExceptionObject(ValidationException::withMessages(['receipt' => __('messages.billing_receipt_required')]));
        try {
            app(Payments::class)->submit($invoice, $data, $this->owner);
        } finally {
            $cash = app(Payments::class)->submit($invoice, [...$data, 'method' => 'cash'], $this->owner);
            $this->assertSame(PaymentStatus::Pending, $cash->status);
            Notification::assertSentTo($this->admin, PaymentSubmitted::class);
        }
    }

    #[Test]
    public function approving_the_payment_activates_the_farm_for_one_term(): void
    {
        $this->freezeTime();
        $invoice = $this->billing()->order($this->farm, $this->basic, [$this->addon('fruit_tracking')->id], BillingCycle::Yearly, $this->owner);
        $this->pay($invoice);

        $invoice->refresh();
        $subscription = $invoice->subscription;
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($subscription->ends_at->equalTo(now()->startOfSecond()->addYear()));
        $this->assertSame($this->admin->id, $subscription->approved_by_id);
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::FruitTracking));
        Notification::assertSentTo($this->owner, PaymentReviewed::class);
        Notification::assertSentTo($this->owner, InvoicePaid::class);
    }

    #[Test]
    public function partial_payments_add_up_and_the_admin_can_correct_the_amount_received(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);

        $payment = app(Payments::class)->submit($invoice, ['amount' => 20000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->owner);
        app(Payments::class)->approve($payment, $this->admin, 18000);
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->refresh()->status);
        $this->assertEquals(12000, (float) $invoice->balance());

        $this->pay($invoice);
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertEquals(30000, (float) $invoice->amount_paid);
    }

    #[Test]
    public function a_rejected_payment_tells_the_owner_why_and_changes_nothing(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $payment = app(Payments::class)->submit($invoice, ['amount' => 30000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->owner);

        app(Payments::class)->reject($payment, $this->admin, 'لم يصل المبلغ');

        $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);
        $this->assertSame(InvoiceStatus::Unpaid, $invoice->refresh()->status);
        Notification::assertSentTo($this->owner, PaymentReviewed::class, fn (PaymentReviewed $n) => str_contains(
            $n->toDatabase($this->owner->fresh())['body'] ?? '', 'لم يصل المبلغ',
        ));
    }

    #[Test]
    public function only_platform_admins_review_payments(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $payment = app(Payments::class)->submit($invoice, ['amount' => 30000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->owner);

        $this->expectException(LogicException::class);
        app(Payments::class)->approve($payment, $this->owner);
    }

    #[Test]
    public function a_renewal_continues_from_the_end_date(): void
    {
        $this->freezeTime();
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $this->pay($invoice);
        $firstEnd = $invoice->subscription->refresh()->ends_at->copy();

        $this->travel(20)->days();
        $renewal = $this->billing()->renew($this->farm, $this->owner);
        $this->assertSame(InvoiceKind::Renewal, $renewal->kind);
        $this->assertTrue($renewal->period_starts_at->equalTo($firstEnd));
        $this->pay($renewal);

        $this->assertTrue($invoice->subscription->refresh()->ends_at->equalTo($firstEnd->copy()->addMonth()));
        $this->assertSame(1, Subscription::query()->where('farm_id', $this->farm->id)->count());
    }

    #[Test]
    public function a_renewal_after_the_farm_became_read_only_starts_on_the_payment_date(): void
    {
        $this->freezeTime();
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $this->pay($invoice);
        $subscription = $invoice->subscription->refresh();
        $subscription->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDays(30)])->save();

        $renewal = $this->billing()->renew($this->farm, $this->owner);
        $this->assertNull($renewal->period_starts_at);
        $this->pay($renewal);

        $this->assertSame(SubscriptionStatus::Active, $subscription->refresh()->status);
        $this->assertTrue($subscription->ends_at->equalTo(now()->startOfSecond()->addMonth()));
    }

    #[Test]
    public function adding_an_add_on_mid_term_costs_only_the_days_left(): void
    {
        $this->freezeTime();
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $this->pay($invoice);
        $subscription = $invoice->subscription->refresh();
        $termDays = (int) $subscription->ends_at->copy()->subMonth()->diffInDays($subscription->ends_at);
        $this->travel(10)->days();

        $change = $this->billing()->order($this->farm, $this->basic, [$this->addon('agri_doctor')->id], BillingCycle::Monthly, $this->owner);

        $daysLeft = $termDays - 10;
        $this->assertSame(InvoiceKind::Change, $change->kind);
        $this->assertSame($daysLeft, $change->lines[0]->days);
        $this->assertEquals(round(15000 * $daysLeft / $termDays), (float) $change->total);
        $this->assertFalse(app(Entitlements::class)->enabled($this->farm, FeatureCode::AgriDoctor));

        $this->pay($change);
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::AgriDoctor));
        $this->assertTrue($subscription->refresh()->ends_at->equalTo($change->period_ends_at), 'the end date does not move');
    }

    #[Test]
    public function an_upgrade_charges_the_price_difference_for_the_days_left(): void
    {
        $this->freezeTime();
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $this->pay($invoice);
        $subscription = $invoice->subscription->refresh();
        $termDays = (int) $subscription->ends_at->copy()->subMonth()->diffInDays($subscription->ends_at);

        $change = $this->billing()->order($this->farm, $this->pro, [], BillingCycle::Monthly, $this->owner);
        $this->assertEquals(30000, (float) $change->total);
        $this->assertSame($termDays, $change->lines[0]->days);
        $this->pay($change);

        $this->assertSame($this->pro->id, $subscription->refresh()->package_id);
    }

    #[Test]
    public function removals_and_downgrades_wait_for_the_next_renewal(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->pro, [$this->addon('fruit_tracking')->id], BillingCycle::Monthly, $this->owner);
        $this->pay($invoice);
        $subscription = $invoice->subscription->refresh();

        $nothing = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Yearly, $this->owner);

        $this->assertNull($nothing, 'nothing to pay now');
        $subscription->refresh();
        $this->assertSame($this->pro->id, $subscription->package_id);
        $this->assertTrue(app(Entitlements::class)->enabled($this->farm, FeatureCode::FruitTracking));
        $this->assertSame($this->basic->id, $subscription->scheduled_package_id);

        $renewal = $this->billing()->renew($this->farm, $this->owner);
        $this->assertEquals(300000, (float) $renewal->total);
        $this->assertSame(BillingCycle::Yearly, $renewal->billing_cycle);
        $this->pay($renewal);

        $subscription->refresh();
        $this->assertSame($this->basic->id, $subscription->package_id);
        $this->assertSame(BillingCycle::Yearly, $subscription->billing_cycle);
        $this->assertNull($subscription->scheduled_package_id);
        app(Entitlements::class)->flush();
        $this->assertCount(0, $subscription->addons()->get());
    }

    #[Test]
    public function paying_for_a_plan_ends_the_free_trial(): void
    {
        $trial = $this->subscribe($this->farm, addonCodes: ['agri_doctor'], attributes: [
            'status' => SubscriptionStatus::Trial, 'trial_ends_at' => now()->addDays(10), 'ends_at' => now()->addDays(10),
        ]);

        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $this->assertSame(InvoiceKind::New, $invoice->kind);
        $this->pay($invoice);

        $this->assertSame(SubscriptionStatus::Cancelled, $trial->refresh()->status);
        $this->assertFalse(app(Entitlements::class)->enabled($this->farm, FeatureCode::AgriDoctor));
    }

    #[Test]
    public function the_admin_gives_a_discount_and_records_money_received_directly(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);

        $this->billing()->discount($invoice, 5000, 'عميل قديم', $this->admin);
        $this->assertEquals(25000, (float) $invoice->refresh()->total);
        $this->assertSame('خصم: عميل قديم', $invoice->lines->last()->label('ar'));

        try {
            $this->billing()->discount($invoice, 40000, null, $this->admin);
            $this->fail('A discount larger than the invoice was accepted.');
        } catch (ValidationException) {
        }

        app(Payments::class)->record($invoice, ['amount' => 25000, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->admin);
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
    }

    #[Test]
    public function a_free_invoice_is_settled_by_the_admin_with_a_zero_payment(): void
    {
        $this->basic->forceFill(['price_monthly' => 0])->save();
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);

        app(Payments::class)->record($invoice, ['amount' => 0, 'method' => 'other', 'paid_on' => now()->toDateString()], $this->admin);

        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
        $this->assertSame(SubscriptionStatus::Active, $invoice->subscription->status);
    }

    #[Test]
    public function the_package_limits_the_people_on_a_farm(): void
    {
        $this->pay($this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner));
        $maxUsers = Feature::query()->where('code', FeatureCode::MaxUsers->value)->value('id');
        $this->basic->featureValues()->where('feature_id', $maxUsers)->update(['limit_value' => 1]);
        app(Entitlements::class)->flush();

        $members = app(Members::class);
        $members->add($this->organization, ['email' => 'w1@example.test', 'name' => 'W1', 'role' => 'worker', 'membership_type' => 'member', 'farm_ids' => [$this->farm->id]], $this->owner);

        $this->expectException(ValidationException::class);
        $members->add($this->organization, ['email' => 'w2@example.test', 'name' => 'W2', 'role' => 'worker', 'membership_type' => 'member', 'farm_ids' => [$this->farm->id]], $this->owner);
    }

    #[Test]
    public function owners_and_admins_download_the_invoice_pdf_and_others_cannot(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $payment = app(Payments::class)->submit($invoice, ['amount' => 30000, 'method' => 'bank_transfer', 'paid_on' => now()->toDateString()], $this->owner, UploadedFile::fake()->image('r.jpg'));

        foreach (['ar', 'en'] as $language) {
            $this->actingAs($this->owner)->get(route('billing.invoices.pdf', ['invoice' => $invoice, 'lang' => $language]))
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        }
        $this->actingAs($this->admin)->get(route('billing.invoices.pdf', $invoice))->assertOk();
        $this->actingAs($this->admin)->get(route('billing.payments.receipt', $payment))->assertOk();

        $supervisor = $this->memberOf($this->organization, Role::Supervisor);
        $this->actingAs($supervisor)->get(route('billing.invoices.pdf', $invoice))->assertForbidden();
        $stranger = $this->memberOf(Organization::factory()->create(), Role::OrgOwner);
        $this->actingAs($stranger)->get(route('billing.payments.receipt', $payment))->assertForbidden();
    }

    #[Test]
    public function next_to_a_payment_still_waiting_only_the_missing_amount_can_be_paid(): void
    {
        $invoice = $this->billing()->order($this->farm, $this->basic, [], BillingCycle::Monthly, $this->owner);
        $cash = fn (int $amount) => app(Payments::class)->submit($invoice, ['amount' => $amount, 'method' => 'cash', 'paid_on' => now()->toDateString()], $this->owner);
        $refused = function (int $amount) use ($cash): string {
            try {
                $cash($amount);
            } catch (ValidationException $e) {
                return $e->errors()['amount'][0];
            }
            $this->fail("A second payment of {$amount} was accepted.");
        };

        $cash(20000);
        $this->assertSame('10000.00', $invoice->missing());
        $this->assertSame(__('messages.billing_payment_above_missing', ['amount' => Money::format('10000.00')]), $refused(30000));
        $rest = $cash(10000);
        $this->assertSame(__('messages.billing_payment_waiting'), $refused(1));

        // A rejected payment is missing again.
        app(Payments::class)->reject($rest, $this->admin, 'No money arrived');
        $this->assertSame('10000.00', $invoice->missing());
        $cash(10000);
    }
}
