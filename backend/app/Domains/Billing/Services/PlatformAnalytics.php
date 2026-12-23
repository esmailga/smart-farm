<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Billing\Enums\SubscriptionStatus;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The platform's own figures for its administrators: money received, subscriptions and
 * customers. A farm's harvest, costs or profit are never part of them.
 *
 * Deleted farms, and those of deleted organizations, are not counted as customers; money
 * they paid was still received.
 */
class PlatformAnalytics
{
    /** An organization is quiet when nobody in it signed in or changed anything for this long. */
    public const QUIET_DAYS = 30;

    public const RENEWAL_DAYS = 30;

    public const MONTHS = 12;

    /** @var Collection<int, Subscription>|null */
    private ?Collection $current = null;

    public function __construct(private readonly SubscriptionBilling $billing) {}

    /**
     * Approved payments by the day the customer paid, oldest month first.
     *
     * @return array<string, float> "2026-12" => amount
     */
    public function received(): array
    {
        $months = $this->monthKeys();

        return $this->byMonth($months, DB::table('payment_submissions')->whereNull('deleted_at')->where('status', PaymentStatus::Approved->value)
            ->whereBetween('paid_on', [$months[0].'-01', $this->today()->endOfMonth()->toDateString()])
            ->groupByRaw("to_char(paid_on, 'YYYY-MM')")->selectRaw("to_char(paid_on, 'YYYY-MM') AS month, SUM(COALESCE(approved_amount, amount)) AS value")->pluck('value', 'month'));
    }

    /** @return array{amount: float, count: int} what is left to pay on open invoices */
    public function owed(): array
    {
        $row = DB::table('invoices')->whereNull('deleted_at')->where('status', InvoiceStatus::Unpaid->value)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(total - amount_paid), 0) AS amount')->first();

        return ['amount' => (float) $row->amount, 'count' => (int) $row->n];
    }

    /** @return array{amount: float, count: int} payments recorded by customers that nobody has reviewed */
    public function waiting(): array
    {
        $row = DB::table('payment_submissions')->whereNull('deleted_at')->where('status', PaymentStatus::Pending->value)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount')->first();

        return ['amount' => (float) $row->amount, 'count' => (int) $row->n];
    }

    /** @return array{amount: float, count: int} paid subscriptions that end soon, at what their renewal costs today */
    public function renewals(): array
    {
        $due = $this->currentSubscriptions()->filter(fn (Subscription $s) => $s->status === SubscriptionStatus::Active
            && $s->trial_ends_at === null && $s->ends_at !== null && $s->ends_at->lte(now()->addDays(self::RENEWAL_DAYS)));

        return ['amount' => (float) $due->sum(fn (Subscription $s) => $this->billing->renewalPrice($s)->toFloat()), 'count' => $due->count()];
    }

    /**
     * Farms by where they stand with billing, by the same rules as FarmBillingStatus.
     *
     * @return array{trial: int, active: int, grace: int, expired: int, pending: int, none: int}
     */
    public function farmStates(): array
    {
        $states = ['trial' => 0, 'active' => 0, 'grace' => 0, 'expired' => 0, 'pending' => 0, 'none' => 0];
        $current = $this->currentSubscriptions();
        foreach ($current as $subscription) {
            $states[$subscription->status->value]++;
        }
        $rest = $this->farms()->whereNotIn('f.id', $current->pluck('farm_id'))
            ->leftJoin('subscriptions as s', fn ($join) => $join->on('s.farm_id', '=', 'f.id')->whereNull('s.deleted_at'))
            ->groupBy('f.id')->selectRaw('BOOL_OR(s.starts_at IS NOT NULL) AS started, BOOL_OR(s.status = ?) AS pending', [SubscriptionStatus::Pending->value])->get();
        foreach ($rest as $farm) {
            $states[$farm->started ? 'expired' : ($farm->pending ? 'pending' : 'none')]++;
        }

        return $states;
    }

    /** @return list<array{name: string, farms: int}> paid farms on each package, most first */
    public function packages(): array
    {
        return $this->paid()->groupBy('package_id')->map(fn (Collection $g) => ['name' => (string) $g->first()->package?->name, 'farms' => $g->count()])
            ->sortByDesc('farms')->values()->all();
    }

    /**
     * Paid farms with each add-on. Trials come with every add-on, so they say nothing about what is wanted.
     *
     * @return list<array{name: string, farms: int}>
     */
    public function addons(): array
    {
        $farms = $this->paid()->flatMap(fn (Subscription $s) => $s->addons->filter(fn (Addon $a) => $a->getRelationValue('pivot')->isActiveAt(now()))->pluck('id')->unique())->countBy();

        return Addon::query()->orderBy('sort')->get()->filter(fn (Addon $a) => $a->is_active || $farms->has($a->id))
            ->map(fn (Addon $a) => ['name' => $a->name, 'farms' => (int) ($farms[$a->id] ?? 0)])->sortByDesc('farms')->values()->all();
    }

    /** @return array{ended: int, paid: int} trials that are over, and those whose farm got a paid subscription */
    public function trials(): array
    {
        $row = DB::query()->fromSub($this->farms()->join('subscriptions as t', 't.farm_id', '=', 'f.id')
            ->whereNull('t.deleted_at')->whereNotNull('t.trial_ends_at')->whereNotNull('t.starts_at')
            ->selectRaw("t.farm_id, (t.status <> 'trial' OR t.trial_ends_at <= ?) AS ended", [now()])
            ->selectRaw('EXISTS (SELECT 1 FROM subscriptions p WHERE p.farm_id = t.farm_id AND p.deleted_at IS NULL AND p.trial_ends_at IS NULL AND p.starts_at >= t.starts_at) AS paid'), 't')
            ->selectRaw('COUNT(DISTINCT farm_id) FILTER (WHERE ended OR paid) AS ended, COUNT(DISTINCT farm_id) FILTER (WHERE paid) AS paid')->first();

        return ['ended' => (int) $row->ended, 'paid' => (int) $row->paid];
    }

    /** @return array{organizations: int, farms: int, hectares: float, plants: int, users: int, photo_bytes: int} */
    public function customers(): array
    {
        $farms = $this->farms()->selectRaw('COUNT(*) AS farms, COALESCE(SUM(f.area_m2), 0) / 10000 AS hectares')->first();
        $photos = DB::selectOne('SELECT (SELECT COALESCE(SUM(size), 0) FROM health_case_photos)
            + (SELECT COALESCE(SUM(photo_size), 0) FROM fruit_measurements) + (SELECT COALESCE(SUM(size), 0) FROM plant_note_photos) AS bytes');

        return [
            'organizations' => Organization::query()->count(),
            'farms' => (int) $farms->farms, 'hectares' => round((float) $farms->hectares, 1),
            'plants' => $this->farms()->join('plants as p', 'p.farm_id', '=', 'f.id')->whereNull('p.deleted_at')->whereNotIn('p.status', ['dead', 'removed'])->count(),
            'users' => self::members()->whereNull('o.deleted_at')->distinct()->count('u.id'),
            'photo_bytes' => (int) $photos->bytes,
        ];
    }

    /** @return array<string, float> "2026-12" => organizations registered, oldest month first */
    public function newOrganizations(): array
    {
        $months = $this->monthKeys();
        $zone = $this->today()->timezoneName;
        $month = "to_char(created_at AT TIME ZONE 'UTC' AT TIME ZONE ?, 'YYYY-MM')";

        return $this->byMonth($months, DB::table('organizations')->whereNull('deleted_at')
            ->where('created_at', '>=', CarbonImmutable::parse($months[0].'-01', $zone)->utc())
            ->selectRaw("{$month} AS month, COUNT(*) AS value", [$zone])->groupBy('month')->pluck('value', 'month'));
    }

    /**
     * Organizations registered before the quiet time began in which none of the customer's own people
     * signed in or changed anything since. The platform's doctors, engineers and administrators don't count.
     *
     * @return Builder<Organization>
     */
    public function quietOrganizations(): Builder
    {
        $since = now()->subDays(self::QUIET_DAYS);
        $people = fn () => self::members()->whereNull('m.vetted_professional_id')->whereColumn('m.organization_id', 'organizations.id');
        $changes = fn () => DB::table('activity_log as a')->whereColumn('a.organization_id', 'organizations.id')
            ->whereIn('a.causer_id', $people()->select('u.id'));
        $signedIn = $people()->selectRaw('MAX(u.last_login_at)');
        $changed = $changes()->selectRaw('MAX(a.created_at)');

        return Organization::query()->where('organizations.created_at', '<', $since)
            ->whereNotExists($people()->where('u.last_login_at', '>=', $since))
            ->whereNotExists($changes()->where('a.created_at', '>=', $since))
            ->select('organizations.*')
            ->selectRaw("GREATEST(({$signedIn->toSql()}), ({$changed->toSql()})) AS last_seen_at", [...$signedIn->getBindings(), ...$changed->getBindings()])
            ->withCount('farms');
    }

    /** The people of organizations who can still sign in, without the platform's administrators. */
    private static function members(): QueryBuilder
    {
        return DB::table('organization_user as m')->join('users as u', 'u.id', '=', 'm.user_id')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where('m.status', 'active')->where(fn ($q) => $q->whereNull('m.expires_at')->orWhere('m.expires_at', '>', now()))
            ->whereNull('u.deleted_at')->where('u.is_active', true)->where('u.is_platform_admin', false);
    }

    private function farms(): QueryBuilder
    {
        return DB::table('farms as f')->join('organizations as o', 'o.id', '=', 'f.organization_id')->whereNull('f.deleted_at')->whereNull('o.deleted_at');
    }

    /** @return Collection<int, Subscription> the one that decides what each farm has now */
    private function currentSubscriptions(): Collection
    {
        return $this->current ??= Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('farm_id', $this->farms()->select('f.id'))
            ->current()->with(['package', 'addons'])->latest('starts_at')->get()->unique('farm_id')->values();
    }

    /** @return Collection<int, Subscription> */
    private function paid(): Collection
    {
        return $this->currentSubscriptions()->filter(fn (Subscription $s) => $s->status !== SubscriptionStatus::Trial);
    }

    /** @return non-empty-list<string> the last months, this one included */
    private function monthKeys(): array
    {
        $first = $this->today()->startOfMonth()->subMonths(self::MONTHS - 1);

        return array_map(fn (int $i) => $first->addMonths($i)->format('Y-m'), range(0, self::MONTHS - 1));
    }

    /** The administrator's calendar day. */
    private function today(): CarbonImmutable
    {
        $user = auth()->user();

        return CarbonImmutable::now($user instanceof User && $user->timezone ? $user->timezone : 'Asia/Aden');
    }

    /**
     * @param  non-empty-list<string>  $months
     * @param  Collection<array-key, mixed>  $values
     * @return array<string, float>
     */
    private function byMonth(array $months, Collection $values): array
    {
        return array_combine($months, array_map(fn (string $m) => (float) ($values[$m] ?? 0), $months));
    }
}
