<?php

namespace App\Domains\Billing\Services;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\FeatureType;
use App\Domains\Billing\Models\Subscription;
use App\Domains\Farms\Models\Farm;

/**
 * Resolves what a farm is allowed to use, from its current subscription's package
 * plus any active add-ons.
 *
 * Merge rules when the same feature appears in the package and add-ons:
 *  - boolean: enabled if any source enables it
 *  - limit:   the highest value wins; null (unlimited) beats any number
 *  - missing everywhere: disabled / limit 0
 */
class Entitlements
{
    /** @var array<string, array<string, array{enabled: bool, limit: int|null}>> */
    private array $resolved = [];

    public function enabled(Farm $farm, FeatureCode $feature): bool
    {
        return $this->resolve($farm)[$feature->value]['enabled'] ?? false;
    }

    /** Returns null for unlimited, 0 when the feature is not included. */
    public function limit(Farm $farm, FeatureCode $feature): ?int
    {
        $entry = $this->resolve($farm)[$feature->value] ?? null;

        if ($entry === null || ! $entry['enabled']) {
            return 0;
        }

        return $entry['limit'];
    }

    /**
     * The limit only when the farm's package or an add-on actually sets one.
     * Returns null when there is no subscription, the feature is not listed, it is
     * switched off, or it is listed as unlimited. Used where the agreed rule is
     * "enforce only if a limit is set" (e.g. max plants before billing goes live).
     */
    public function definedLimit(Farm $farm, FeatureCode $feature): ?int
    {
        $entry = $this->resolve($farm)[$feature->value] ?? null;

        return ($entry !== null && $entry['enabled']) ? $entry['limit'] : null;
    }

    public function withinLimit(Farm $farm, FeatureCode $feature, int $wanted): bool
    {
        $limit = $this->limit($farm, $feature);

        return $limit === null || $wanted <= $limit;
    }

    public function flush(?Farm $farm = null): void
    {
        if ($farm) {
            unset($this->resolved[$farm->getKey()]);
        } else {
            $this->resolved = [];
        }
    }

    /** @return array<string, array{enabled: bool, limit: int|null}> */
    public function resolve(Farm $farm): array
    {
        return $this->resolved[$farm->getKey()] ??= $this->compute($farm);
    }

    /** @return array<string, array{enabled: bool, limit: int|null}> */
    private function compute(Farm $farm): array
    {
        $now = now();

        $subscription = Subscription::query()
            ->withoutGlobalScopes()
            ->where('farm_id', $farm->getKey())
            ->current($now)
            ->with(['package.features', 'addons.features'])
            ->latest('starts_at')
            ->first();

        if (! $subscription) {
            return [];
        }

        $sources = [$subscription->package->features];
        foreach ($subscription->addons as $addon) {
            if ($addon->pivot->isActiveAt($now) && $addon->is_active) {
                $sources[] = $addon->features;
            }
        }

        $result = [];
        foreach ($sources as $features) {
            foreach ($features as $feature) {
                $code = $feature->code;
                $enabled = (bool) $feature->pivot->enabled;
                $limit = $feature->type === FeatureType::Limit ? $feature->pivot->limit_value : null;

                if (! $enabled) {
                    $result[$code] ??= ['enabled' => false, 'limit' => 0];

                    continue;
                }

                if (! isset($result[$code]) || ! $result[$code]['enabled']) {
                    $result[$code] = ['enabled' => true, 'limit' => $limit];

                    continue;
                }

                $current = $result[$code]['limit'];
                $result[$code]['limit'] = ($current === null || $limit === null) ? null : max($current, $limit);
            }
        }

        return $result;
    }
}
