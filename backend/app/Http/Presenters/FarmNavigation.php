<?php

namespace App\Http\Presenters;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** A farm's pages in the web app that one person may open, each with the area whose colour it takes. */
final class FarmNavigation
{
    /** page => [area, route] */
    private const PAGES = [
        'map' => ['farms', 'farms.map'],
        'harvests' => ['harvest', 'farms.harvests.index'],
        'fruit' => ['crops', 'farms.fruit.index'],
        'cases' => ['health', 'farms.cases.index'],
        'weather' => ['water', 'farms.weather'],
        'imagery' => ['system', 'farms.imagery'],
        'analytics' => ['analytics', 'farms.analytics'],
    ];

    /** Pages opened from another one, by the part of the route name after "farms.": [page, area]. */
    private const INNER = [
        'plants' => ['map', 'farms'], 'labels' => ['map', 'farms'],
        'lots' => ['harvests', 'harvest'], 'fruits' => ['fruit', 'crops'],
        'treatments' => ['cases', 'health'], 'samples' => [null, 'soil'],
    ];

    public function __construct(private readonly AccessManager $access, private readonly Entitlements $entitlements) {}

    /** @return list<array{key: string, area: string, url: string}> */
    public function links(User $user, Farm $farm): array
    {
        $links = [];
        foreach (self::PAGES as $page => [$area, $route]) {
            if ($this->allows($user, $farm, $page)) {
                $links[] = ['key' => $page, 'area' => $area, 'url' => route($route, $farm)];
            }
        }

        return $links;
    }

    /** @return array{active: string|null, area: string|null} the page and area of the current address */
    public function current(Request $request): array
    {
        $part = explode('.', (string) $request->route()?->getName())[1] ?? '';
        [$page, $area] = self::INNER[$part] ?? [isset(self::PAGES[$part]) ? $part : null, self::PAGES[$part][0] ?? null];

        return ['active' => $page, 'area' => $area];
    }

    /**
     * For pages outside a farm: every farm the person can open with its pages, and the organization panels they may open.
     * Platform admins reach every farm from the farm list, so only farms of their own organizations are here.
     *
     * @return array{farms: list<array{id: string, name: string, links: list<array{key: string, area: string, url: string}>}>, organizations: list<array{id: string, name: string, url: string}>}
     */
    public function home(User $user): array
    {
        $organizations = $user->usableOrganizations()->orderBy('name')->get()
            ->filter(fn (Organization $organization) => $this->access->canUseWebIn($user, $organization))
            ->values();
        $farms = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('organization_id', $organizations->modelKeys())->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('view', $farm));

        return [
            'farms' => $farms->map(fn (Farm $farm) => ['id' => $farm->id, 'name' => $farm->name, 'links' => $this->links($user, $farm)])
                ->filter(fn (array $farm) => $farm['links'] !== [])->values()->all(),
            'organizations' => $organizations->filter(fn (Organization $o) => $this->access->opensPanel($user, $o))
                ->map(fn (Organization $o) => ['id' => $o->id, 'name' => $o->name, 'url' => url('/org/'.$o->slug)])->values()->all(),
        ];
    }

    private function allows(User $user, Farm $farm, string $page): bool
    {
        if ($page === 'cases') {
            return Gate::forUser($user)->any(['report', 'viewAll'], [HealthCase::class, $farm]);
        }

        if ($page === 'fruit') {
            return Gate::forUser($user)->allows('viewFruit', [Fruit::class, $farm]);
        }
        if ($page === 'imagery' && ! $this->entitlements->enabled($farm, FeatureCode::SatelliteImagery)) {
            return false;
        }

        return $user->is_platform_admin || $this->access->canOnFarm($user, $farm, match ($page) {
            'map' => Permission::MapView,
            'harvests' => Permission::HarvestsView,
            'weather' => Permission::WeatherView,
            'imagery' => Permission::ImageryView,
            'analytics' => Permission::ReportsView,
        });
    }
}
