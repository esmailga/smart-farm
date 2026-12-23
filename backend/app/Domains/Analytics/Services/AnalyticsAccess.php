<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Models\User;

/** Which analyses a person may open on a farm, and which ones the farm's plan includes. */
class AnalyticsAccess
{
    /** In the order they are shown. */
    public const TABS_ORDER = ['fertilizer', 'costs', 'yield', 'conditions', 'soil', 'disease', 'compare', 'reports'];

    /** What a person needs besides "See reports". */
    private const TABS = [
        'fertilizer' => [Permission::HarvestsView, Permission::FertilizationView],
        'costs' => [Permission::CostsView],
        'yield' => [Permission::HarvestsView],
        'conditions' => [Permission::HarvestsView],
        'soil' => [Permission::HarvestsView, Permission::LabTestsView],
        'disease' => [Permission::HealthCasesView],
        'compare' => [Permission::HarvestsView],
        'reports' => [Permission::HarvestsView],
    ];

    public function __construct(
        private readonly AccessManager $access,
        private readonly Entitlements $entitlements,
    ) {}

    public function can(User $user, Farm $farm, Permission $permission): bool
    {
        return $user->is_platform_admin || $this->access->canOnFarm($user, $farm, $permission);
    }

    /** @return list<string> */
    public function tabs(User $user, Farm $farm): array
    {
        if (! $this->can($user, $farm, Permission::ReportsView)) {
            return [];
        }

        return array_keys(array_filter(self::TABS, fn (array $needs) => collect($needs)->every(fn (Permission $p) => $this->can($user, $farm, $p))));
    }

    public function included(Farm $farm, string $tab): bool
    {
        return match ($tab) {
            'fertilizer' => $this->entitlements->enabled($farm, FeatureCode::FertilizerEffect),
            'disease' => $this->entitlements->enabled($farm, FeatureCode::DiseaseSpread),
            default => $this->advanced($farm),
        };
    }

    public function advanced(Farm $farm): bool
    {
        return $this->entitlements->enabled($farm, FeatureCode::AnalyticsAdvanced);
    }
}
