<?php

namespace Tests\Feature\Billing;

use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Package;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Billing\Services\PlatformAnalytics;
use App\Domains\Billing\Services\SubscriptionBilling;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Widgets\AddonsChart;
use App\Filament\Admin\Widgets\CustomerSummary;
use App\Filament\Admin\Widgets\MoneySummary;
use App\Filament\Admin\Widgets\QuietOrganizations;
use App\Filament\Admin\Widgets\ReceivedChart;
use App\Filament\Admin\Widgets\SubscriptionSummary;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The platform administrator's figures, each worked out by hand from the test's records. */
class PlatformAnalyticsTest extends TestCase
{
    private User $admin;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 09:00:00');
        $this->seedReferenceData();
        $this->admin = User::factory()->platformAdmin()->create(['timezone' => 'Asia/Aden']);
        $this->actingAs($this->admin);
        $this->organization = Organization::factory()->create();
        Package::query()->where('code', 'basic')->update(['price_monthly' => 1000, 'price_yearly' => 10000]);
        Addon::query()->where('code', 'agri_doctor')->update(['price_monthly' => 300, 'price_yearly' => 3000]);
        Addon::query()->where('code', 'fruit_tracking')->update(['price_monthly' => 200, 'price_yearly' => 2000]);
    }

    private function figures(): PlatformAnalytics
    {
        app()->forgetInstance(PlatformAnalytics::class);
        app(FarmBillingStatus::class)->flush();

        return app(PlatformAnalytics::class);
    }

    private function farm(?Organization $organization = null, array $attributes = []): Farm
    {
        return $this->farmFor($organization ?? $this->organization, $attributes);
    }

    private function invoice(Farm $farm, float $total, float $paid = 0, string $status = 'unpaid'): string
    {
        $id = (string) Str::uuid7();
        DB::table('invoices')->insert(['id' => $id, 'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'number' => Str::random(12), 'kind' => 'new', 'status' => $status,
            'package_id' => Package::query()->where('code', 'basic')->value('id'), 'billing_cycle' => 'monthly', 'subtotal' => $total, 'total' => $total, 'amount_paid' => $paid, 'issued_at' => now()]);

        return $id;
    }

    private function payment(string $invoice, float $amount, string $on, string $status = 'approved', array $values = []): void
    {
        DB::table('payment_submissions')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $this->organization->id, 'invoice_id' => $invoice, 'amount' => $amount,
            'method' => PaymentMethod::cases()[0]->value, 'paid_on' => $on, 'status' => $status, 'created_at' => now(), ...$values]);
    }

    #[Test]
    public function money_counts_approved_payments_on_the_day_they_were_paid(): void
    {
        $farm = $this->farm();
        $invoice = $this->invoice($farm, 5000, 5000, 'paid');
        $this->payment($invoice, 1000, '2026-12-01');
        $this->payment($invoice, 900, '2026-12-05', values: ['approved_amount' => 700]);
        $this->payment($invoice, 2000, '2026-11-30');            // approved in December, paid in November
        $this->payment($invoice, 400, '2026-01-01');
        $this->payment($invoice, 8000, '2025-12-31');            // before the 12 months
        $this->payment($invoice, 600, '2026-12-02', 'pending');
        $this->payment($invoice, 50, '2026-12-03', 'pending');
        $this->payment($invoice, 999, '2026-12-02', 'rejected');
        $this->payment($invoice, 999, '2026-12-02', values: ['deleted_at' => now()]);
        $this->invoice($farm, 3000, 1000);
        $this->invoice($farm, 500);
        $this->invoice($farm, 7000, 0, 'cancelled');

        $figures = $this->figures();
        $received = $figures->received();
        $this->assertCount(12, $received);
        $this->assertSame([400.0, 2000.0, 1700.0, 4100.0], [$received['2026-01'], $received['2026-11'], $received['2026-12'], array_sum($received)]);
        $this->assertSame(['amount' => 2500.0, 'count' => 2], $figures->owed());
        $this->assertSame(['amount' => 650.0, 'count' => 2], $figures->waiting());
    }

    #[Test]
    public function a_month_starts_on_the_administrators_calendar(): void
    {
        $this->travelTo('2026-12-31 22:00:00'); // already 1 January in Aden
        $this->assertSame('2027-01', array_key_last($this->figures()->received()));
        DB::table('organizations')->where('id', $this->organization->id)->update(['created_at' => '2026-11-30 21:30:00']);
        $this->assertSame(['2026-12' => 1.0], array_filter($this->figures()->newOrganizations()));
    }

    #[Test]
    public function renewals_are_valued_as_the_next_invoice_will_be(): void
    {
        $this->subscribe($this->farm(), 'basic', ['agri_doctor'], ['ends_at' => now()->addDays(30)]);                      // 1300
        $changed = $this->farm();
        $doctor = Addon::query()->where('code', 'fruit_tracking')->value('id');
        $this->subscribe($changed, 'basic', ['agri_doctor'], ['ends_at' => now()->addDays(3), 'scheduled_addon_ids' => [$doctor], 'scheduled_billing_cycle' => 'yearly']); // 12000
        $this->subscribe($this->farm(), 'basic', [], ['ends_at' => now()->addDays(31)]);
        $this->subscribe($this->farm(), 'basic', [], ['status' => 'grace', 'ends_at' => now()->subDay(), 'grace_ends_at' => now()->addDays(5)]);
        $this->subscribe($this->farm(), 'basic', [], ['status' => 'trial', 'trial_ends_at' => now()->addDays(5), 'ends_at' => null]);

        $this->assertSame(['amount' => 13300.0, 'count' => 2], $this->figures()->renewals());
        $this->assertSame('12000.00', app(SubscriptionBilling::class)->renew($changed, $this->admin)->total);
    }

    #[Test]
    public function every_farm_is_in_one_state_and_plans_count_paid_farms(): void
    {
        $trial = ['status' => 'trial', 'trial_ends_at' => now()->addDays(5), 'ends_at' => null];
        $this->subscribe($this->farm(), 'basic', ['agri_doctor']);
        $this->subscribe($this->farm(), 'basic', ['agri_doctor', 'fruit_tracking'], ['status' => 'grace', 'ends_at' => now()->subDay(), 'grace_ends_at' => now()->addDay()]);
        $this->subscribe($this->farm(), 'basic', ['fruit_tracking', 'satellite_imagery'], $trial);
        $this->subscribe($this->farm(), 'basic', [], [...$trial, 'trial_ends_at' => now()->subHour()]);          // over, not marked yet
        $this->subscribe($this->farm(), 'basic', [], ['status' => 'expired', 'ends_at' => now()->subMonth()]);
        $this->subscribe($this->farm(), 'basic', [], ['status' => 'pending', 'starts_at' => null, 'ends_at' => null]);
        $this->farm();
        $converted = $this->farm();
        $this->subscribe($converted, 'basic', [], ['status' => 'cancelled', 'starts_at' => now()->subDays(20), 'trial_ends_at' => now()->subDays(6), 'ends_at' => null]);
        $this->subscribe($converted);
        $this->subscribe($this->farm(attributes: ['deleted_at' => now()]));

        $figures = $this->figures();
        $states = $figures->farmStates();
        $this->assertSame(['trial' => 1, 'active' => 2, 'grace' => 1, 'expired' => 2, 'pending' => 1, 'none' => 1], $states);
        $one = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')->get()->countBy(fn (Farm $f) => app(FarmBillingStatus::class)->of($f)['state'])->all();
        $this->assertEqualsCanonicalizing($states, $one);

        $this->assertSame([3], array_column($figures->packages(), 'farms'));
        $addons = array_column($figures->addons(), 'farms', 'name');
        $this->assertSame([2, 1, 0], array_map(fn (string $code) => $addons[Addon::query()->where('code', $code)->firstOrFail()->name], ['agri_doctor', 'fruit_tracking', 'satellite_imagery']));
        // Of two trials that are over one led to a paid plan; the running one is not judged yet.
        $this->assertSame(['ended' => 2, 'paid' => 1], $figures->trials());
    }

    #[Test]
    public function customers_leave_out_deleted_farms_and_dead_plants(): void
    {
        $farm = $this->farm(attributes: ['area_m2' => 25000]);
        $this->farm(attributes: ['area_m2' => 5000]);
        $gone = $this->farm(attributes: ['area_m2' => 90000, 'deleted_at' => now()]);
        $this->organization->run(function () use ($farm, $gone): void {
            foreach ([[$farm, 'healthy'], [$farm, 'healthy'], [$farm, 'dead'], [$gone, 'healthy']] as [$f, $status]) {
                Plant::query()->create(['farm_id' => $f->id])->forceFill(['status' => $status])->save();
            }
        });
        $this->memberOf($this->organization, Role::OrgOwner);
        $second = $this->memberOf($this->organization, Role::Worker);
        $second->organizations()->attach(Organization::factory()->create()->id, ['id' => (string) Str::uuid7(), 'membership_type' => 'member', 'status' => 'active']);
        $this->memberOf($this->organization, Role::Worker, ['is_active' => false]);

        $this->assertSame(['organizations' => 2, 'farms' => 2, 'hectares' => 3.0, 'plants' => 2, 'users' => 2, 'photo_bytes' => 0], $this->figures()->customers());
    }

    #[Test]
    public function an_organization_is_quiet_when_none_of_its_own_people_used_it(): void
    {
        $make = function (string $name, int $age, ?int $login, ?int $change = null, Role $by = Role::OrgOwner): Organization {
            $organization = Organization::factory()->create(['name' => $name]);
            $user = $this->memberOf($organization, $by, ['last_login_at' => $login === null ? null : now()->subDays($login)]);
            DB::table('activity_log')->where('organization_id', $organization->id)->delete();
            if ($change !== null) {
                DB::table('activity_log')->insert(['description' => 'updated', 'organization_id' => $organization->id, 'causer_type' => $user->getMorphClass(), 'causer_id' => $user->id, 'created_at' => now()->subDays($change)]);
            }
            DB::table('organizations')->where('id', $organization->id)->update(['created_at' => now()->subDays($age)]);

            return $organization;
        };
        $make('signed in', 200, 29);
        $make('changed something', 200, 60, 2);
        $make('new', 29, null);
        $make('quiet', 200, 60, 31);
        $make('never used', 200, null);
        $make('only our doctor', 200, 1, 1, Role::AgriDoctor);
        DB::table('organizations')->where('id', $this->organization->id)->delete();

        $quiet = $this->figures()->quietOrganizations()->orderBy('name')->get();
        $this->assertSame(['never used', 'only our doctor', 'quiet'], $quiet->pluck('name')->all());
        $this->assertSame([null, null, now()->subDays(31)->toDateTimeString()], $quiet->pluck('last_seen_at')->all());
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_dashboard_shows_the_figures(string $locale): void
    {
        $farm = $this->farm();
        $this->subscribe($farm, 'basic', ['agri_doctor'], ['ends_at' => now()->addDays(3)]);
        $this->payment($this->invoice($farm, 4321, 4321, 'paid'), 4321, '2026-12-01');
        DB::table('organizations')->update(['name' => 'Quiet one', 'created_at' => now()->subYear()]);
        $this->admin->forceFill(['locale' => $locale])->save();
        app()->setLocale($locale);
        Filament::setCurrentPanel('admin');
        $this->get('/admin')->assertOk()->assertSee('4,321')->assertSee(__('app.home.money'))->assertSee(__('app.home.farm_plans'))->assertSee(__('app.home.customers'));
        Livewire::test(MoneySummary::class)->assertSee(['4,321', '1,300', __('app.home.renewals', ['days' => 30])]);
        Livewire::test(SubscriptionSummary::class)->assertSee(__('app.home.no_trials'));
        Livewire::test(CustomerSummary::class)->assertSee(__('app.home.users_note'));
        Livewire::test(ReceivedChart::class)->assertSee(__('app.home.received_chart'));
        Livewire::test(AddonsChart::class)->assertSee(__('app.home.by_addon'));
        Livewire::test(QuietOrganizations::class)->assertSee(['Quiet one', __('app.home.never')]);
    }
}
