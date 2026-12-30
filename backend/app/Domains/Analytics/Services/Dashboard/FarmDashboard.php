<?php

namespace App\Domains\Analytics\Services\Dashboard;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analytics\Services\AnalyticsAccess;
use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Billing\Services\FarmBillingStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use App\Support\Uploads\ImageUploads;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

/**
 * The figures owners and managers see first after signing in, for one organization's farms
 * together or one of them. Each block counts only the farms where the person may see it and,
 * for an add-on's block, only the farms that have the add-on.
 */
class FarmDashboard
{
    /** What a block needs: the permission, and the add-on's feature (none: in every package). */
    private const BLOCKS = [
        'harvest' => [Permission::HarvestsView, null],
        'tasks' => [Permission::TasksView, null],
        'health' => [Permission::HealthCasesView, null],
        'plants' => [Permission::MapView, null],
        'money' => [Permission::CostsView, FeatureCode::AnalyticsAdvanced],
        'crops' => [Permission::HarvestsView, FeatureCode::AnalyticsAdvanced],
        'satellite' => [Permission::ImageryView, FeatureCode::SatelliteImagery],
        'fruit' => [Permission::FruitView, FeatureCode::FruitTracking],
        'doctor' => [Permission::HealthCasesView, FeatureCode::AgriDoctor],
        'engineer' => [Permission::FertilizationView, FeatureCode::AgriEngineer],
    ];

    public function __construct(
        private readonly AccessManager $access,
        private readonly AnalyticsAccess $analytics,
        private readonly Entitlements $entitlements,
        private readonly FarmBillingStatus $billing,
        private readonly PlantPlacement $plants,
        private readonly ImageUploads $photos,
        private readonly WorkFigures $work,
        private readonly SeasonFigures $seasons,
        private readonly FieldFigures $field,
    ) {}

    /**
     * The organizations this person runs as an owner or manager, each with its farms in use.
     *
     * @return list<array{organization: Organization, farms: Collection<int, Farm>}>
     */
    public function scopes(User $user): array
    {
        $scopes = [];
        foreach ($user->usableOrganizations()->orderBy('name')->get() as $organization) {
            $farms = $this->farms($user, $organization);
            if ($farms->isNotEmpty()) {
                $scopes[] = ['organization' => $organization, 'farms' => $farms];
            }
        }

        return $scopes;
    }

    /**
     * The organization's farms in use, if this person runs it as an owner or manager; else none.
     *
     * @return Collection<int, Farm>
     */
    public function farms(User $user, Organization $organization): Collection
    {
        if (! $this->access->inOrganization($organization, fn () => $user->hasAnyRole([Role::OrgOwner->value, Role::FarmManager->value]), $user)) {
            return collect();
        }

        return Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)
            ->where('organization_id', $organization->id)->orderBy('name')->get()
            ->filter(fn (Farm $farm) => $this->analytics->can($user, $farm, Permission::ReportsView))->values();
    }

    /**
     * @param  Collection<int, Farm>  $farms  of the organization, already checked by scopes()
     * @return array<string, mixed>
     */
    public function for(User $user, Organization $organization, Collection $farms): array
    {
        return $organization->run(function () use ($user, $organization, $farms): array {
            $registrar = app(PermissionRegistrar::class);
            $team = $registrar->getPermissionsTeamId();
            $registrar->setPermissionsTeamId($organization->getKey());
            try {
                return $this->build($user, $organization, $farms);
            } finally {
                $registrar->setPermissionsTeamId($team);
            }
        });
    }

    /**
     * @param  Collection<int, Farm>  $farms
     * @return array<string, mixed>
     */
    private function build(User $user, Organization $organization, Collection $farms): array
    {
        $blocks = [];
        foreach (self::BLOCKS as $name => [$permission, $feature]) {
            $allowed = $farms->filter(fn (Farm $f) => $this->analytics->can($user, $f, $permission));
            $counted = $allowed->filter(fn (Farm $f) => $feature === null ? $this->hasReports($f) : $this->entitlements->enabled($f, $feature))->values();
            if ($counted->isEmpty()) {
                continue;
            }
            $blocks[$name] = [
                ...match ($name) {
                    'harvest' => $this->seasons->harvest($organization, $counted),
                    'money' => $this->seasons->money($organization, $counted),
                    'crops' => $this->seasons->crops($organization, $counted),
                    'tasks' => $this->work->tasks($counted),
                    'health' => $this->work->health($counted),
                    'doctor' => $this->work->doctor($counted),
                    'engineer' => $this->work->engineer($counted),
                    'plants' => $this->field->plants($counted),
                    'satellite' => $this->field->satellite($counted),
                    'fruit' => $this->field->fruit($organization, $counted),
                },
                // Shown when some of the chosen farms are not counted.
                'farms' => $counted->pluck('name')->all(),
                'partial' => $counted->count() < $farms->count(),
            ];
        }
        $advancedFarm = $farms->first(fn (Farm $f) => $this->entitlements->enabled($f, FeatureCode::AnalyticsAdvanced));
        $pays = $this->access->can($user, $organization, Permission::BillingManage);

        return [
            'currency' => __('billing.currencies.'.$organization->currency),
            'blocks' => $blocks,
            'benchmark' => $advancedFarm !== null ? app(PeerBenchmarks::class)->forDashboard($advancedFarm, $user) : null,
            // Stock is kept for the organization, whichever farm is chosen.
            'stock' => $this->access->can($user, $organization, Permission::InventoryView) ? $this->field->lowStock($organization) : null,
            'plans' => $farms->map(fn (Farm $f) => $this->plan($f))->all(),
            'missing' => $pays ? $this->missing($farms) : [],
            'urls' => [
                'billing' => $pays ? url("/org/{$organization->slug}/billing") : null,
                'stock' => $this->access->opensPanel($user, $organization) ? url("/org/{$organization->slug}/inventory-items") : null,
            ],
        ];
    }

    /** Standard reports: off only when the farm's current package leaves them out. A read-only farm can still be viewed. */
    private function hasReports(Farm $farm): bool
    {
        return $this->entitlements->resolve($farm) === [] || $this->entitlements->enabled($farm, FeatureCode::ReportsStandard);
    }

    /** @return array<string, mixed> */
    private function plan(Farm $farm): array
    {
        $status = $this->billing->of($farm);
        $current = Subscription::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)
            ->current()->with('addons')->latest('starts_at')->first();
        $photoLimit = $this->entitlements->definedLimit($farm, FeatureCode::MaxPhotoStorage);

        return [
            'farm' => $farm->name,
            'state' => $status['state'],
            'state_label' => __('billing.state.'.$status['state']),
            'package' => $status['package'],
            'addons' => $current === null ? [] : $current->addons->filter(fn (Addon $a) => $a->is_active && $a->getRelationValue('pivot')->isActiveAt(now()))->sortBy('sort')->pluck('name')->values()->all(),
            'ends_on' => $status['ends_at']?->copy()->setTimezone($farm->timezone)->toDateString(),
            'plants' => $this->plants->usage($farm),
            'photos_mb' => ['limit' => $photoLimit, 'used' => round($this->photos->usedBytes($farm) / 1024 / 1024, 1)],
        ];
    }

    /**
     * Add-ons on sale that some of the farms don't have, by what each one opens here.
     *
     * @param  Collection<int, Farm>  $farms
     * @return list<array{name: string, farms: list<string>}>
     */
    private function missing(Collection $farms): array
    {
        $features = array_values(array_unique(array_filter(array_map(fn (array $b) => $b[1]?->value, array_values(self::BLOCKS)))));

        return Addon::query()->where('is_active', true)->with('features')->orderBy('sort')->get()->map(function (Addon $addon) use ($farms, $features): array {
            $opens = $addon->features->filter(fn ($f) => in_array($f->code, $features, true) && $f->pivot->enabled)->pluck('code');

            return ['name' => $addon->name, 'farms' => $farms->filter(fn (Farm $farm) => $opens->contains(
                fn (string $code) => ! $this->entitlements->enabled($farm, FeatureCode::from($code)),
            ))->pluck('name')->values()->all()];
        })->filter(fn (array $a) => $a['farms'] !== [])->values()->all();
    }
}
