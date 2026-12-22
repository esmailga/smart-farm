<?php

namespace App\Domains\Catalogue\Services;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Catalogue\Models\Rootstock;
use App\Domains\Farms\Models\Farm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The crop catalogue as one organization sees it (global items, the organization's
 * own items, and its customised copies in place of the global ones), keyed by root id.
 */
class CropCatalogue
{
    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct(private readonly Entitlements $entitlements) {}

    /**
     * Crops for pickers and labels, each with its varieties and rootstocks.
     * Items that are hidden stay in the list (marked active = false) so plants
     * already using them still show a name.
     *
     * @return list<array{id: string, code: string, name: string, category: string, image_url: string|null, active: bool,
     *     varieties: list<array{id: string, name: string, active: bool}>, rootstocks: list<array{id: string, name: string, active: bool}>}>
     */
    public function options(string $organizationId): array
    {
        $key = $organizationId.'|'.app()->getLocale();
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $crops = Crop::query()->visibleCatalogue($organizationId)->orderBy('sort')->get();
        $roots = $crops->map(fn (Crop $c) => $c->rootId())->all();

        $children = fn (string $model) => $model::query()->visibleCatalogue($organizationId)
            ->whereIn('crop_id', $roots)->orderBy('sort')->get()
            ->groupBy('crop_id');
        $varieties = $children(CropVariety::class);
        $rootstocks = $children(Rootstock::class);
        $stages = GrowthStage::query()->whereIn('crop_id', $roots)->orderBy('sort')->get()->groupBy('crop_id');

        $item = fn (Model $m) => ['id' => $m->rootId(), 'name' => (string) $m->getAttribute('name'), 'active' => (bool) $m->getAttribute('is_active')];

        $options = $crops
            ->sortBy(fn (Crop $c) => [$c->sort, $c->name])
            ->map(fn (Crop $crop) => [
                'id' => $crop->rootId(),
                'code' => $crop->code,
                'name' => $crop->name,
                'category' => $crop->category->value,
                'harvest_part' => $crop->harvest_part->value,
                'max_stems' => $crop->max_stems,
                'image_url' => $crop->imageUrl(),
                'active' => $crop->is_active,
                'varieties' => ($varieties[$crop->rootId()] ?? collect())->map($item)->values()->all(),
                'rootstocks' => ($rootstocks[$crop->rootId()] ?? collect())->map($item)->values()->all(),
                'stages' => ($stages[$crop->rootId()] ?? collect())
                    ->map(fn (GrowthStage $g) => ['id' => $g->id, 'code' => $g->bbch_code, 'name' => $g->name])->values()->all(),
            ])->values()->all();

        return $this->cache[$key] = $options;
    }

    /** @return Collection<string, array<string, mixed>> crops keyed by root id */
    public function byId(string $organizationId): Collection
    {
        return collect($this->options($organizationId))->keyBy('id');
    }

    public function flush(): void
    {
        $this->cache = [];
        $this->names = [];
    }

    /**
     * Checks that the crop, variety and rootstock exist for the organization, are
     * active, and fit together. Returns the root ids to store on the plant.
     *
     * @return array{crop_id: string|null, crop_variety_id: string|null, rootstock_id: string|null}
     */
    public function resolveSelection(string $organizationId, ?string $cropId, ?string $varietyId, ?string $rootstockId, bool $allowHidden = false): array
    {
        if ($cropId === null && ($varietyId !== null || $rootstockId !== null)) {
            throw ValidationException::withMessages(['crop_id' => __('messages.crop_required_for_variety')]);
        }
        if ($cropId === null) {
            return ['crop_id' => null, 'crop_variety_id' => null, 'rootstock_id' => null];
        }

        $crop = $this->byId($organizationId)->get($cropId);
        if ($crop === null || (! $crop['active'] && ! $allowHidden)) {
            throw ValidationException::withMessages(['crop_id' => __('messages.crop_unknown')]);
        }

        foreach (['crop_variety_id' => [$varietyId, 'varieties'], 'rootstock_id' => [$rootstockId, 'rootstocks']] as $field => [$id, $list]) {
            if ($id === null) {
                continue;
            }
            $match = collect($crop[$list])->firstWhere('id', $id);
            if ($match === null || (! $match['active'] && ! $allowHidden)) {
                throw ValidationException::withMessages([$field => __('messages.crop_part_mismatch')]);
            }
        }

        return ['crop_id' => $cropId, 'crop_variety_id' => $varietyId, 'rootstock_id' => $rootstockId];
    }

    /**
     * The package may cap how many different crops one farm grows (limits.max_crops).
     * Enforced only when the package or an add-on sets a number.
     *
     * @param  string|list<string|null>|null  $cropIds  crops about to be planted
     * @param  list<string>  $exceptPlantIds  plants whose crop is about to change
     * @param  string|null  $exceptUnitId  the area whose crop is about to change
     */
    public function assertCropAllowed(Farm $farm, string|array|null $cropIds, array $exceptPlantIds = [], string $field = 'crop_id', ?string $exceptUnitId = null): void
    {
        $wanted = array_values(array_unique(array_filter((array) $cropIds)));
        if ($wanted === []) {
            return;
        }
        $limit = $this->entitlements->definedLimit($farm, FeatureCode::MaxCrops);
        if ($limit === null) {
            return;
        }

        $inUse = DB::table('plants')->where('farm_id', $farm->getKey())->whereNull('deleted_at')
            ->whereNotNull('crop_id')
            ->when($exceptPlantIds !== [], fn ($q) => $q->whereNotIn('id', $exceptPlantIds))
            ->distinct()->pluck('crop_id')
            ->concat(DB::table('land_units')->where('farm_id', $farm->getKey())->whereNull('deleted_at')->whereNotNull('crop_id')
                ->when($exceptUnitId, fn ($q, $id) => $q->where('id', '!=', $id))->distinct()->pluck('crop_id'))->all();

        if (count(array_unique([...$inUse, ...$wanted])) > $limit) {
            throw ValidationException::withMessages([$field => __('messages.crop_limit_reached', ['limit' => $limit])]);
        }
    }

    /**
     * Finds a crop (and variety) by code or by name in any language, for file imports.
     *
     * @return array{crop_id: string, crop_variety_id: string|null}|string the ids, or an error message
     */
    public function match(string $organizationId, string $crop, ?string $variety): array|string
    {
        $needle = fn (string $s) => mb_strtolower(trim($s));
        $found = collect($this->options($organizationId))->first(function (array $c) use ($crop, $needle, $organizationId): bool {
            return $c['active'] && in_array($needle($crop), $this->namesFor(Crop::class, $c['id'], $organizationId, $c['code']), true);
        });
        if ($found === null) {
            return __('messages.import_unknown_crop', ['value' => $crop]);
        }

        $varietyId = null;
        if ($variety !== null && trim($variety) !== '') {
            $match = collect($found['varieties'])->first(fn (array $v) => $v['active']
                && in_array($needle($variety), $this->namesFor(CropVariety::class, $v['id'], $organizationId), true));
            if ($match === null) {
                return __('messages.import_unknown_variety', ['value' => $variety, 'crop' => $found['name']]);
            }
            $varietyId = $match['id'];
        }

        return ['crop_id' => $found['id'], 'crop_variety_id' => $varietyId];
    }

    /** @var array<string, list<string>> */
    private array $names = [];

    /**
     * Lower-case code and every translation of the item and of the organization's copy.
     *
     * @param  class-string<Model>  $model
     * @return list<string>
     */
    private function namesFor(string $model, string $rootId, string $organizationId, ?string $code = null): array
    {
        return $this->names[$model.$rootId.$organizationId] ??= (function () use ($model, $rootId, $organizationId, $code): array {
            $rows = $model::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereKey($rootId)->orWhere(fn ($o) => $o->where('base_id', $rootId)->where('organization_id', $organizationId)))
                ->get();
            $names = $code !== null ? [mb_strtolower($code)] : [];
            foreach ($rows as $row) {
                foreach ($row->getTranslations('name') as $name) {
                    $names[] = mb_strtolower(trim($name));
                }
                if ($row->getAttribute('code')) {
                    $names[] = mb_strtolower((string) $row->getAttribute('code'));
                }
            }

            return array_values(array_unique($names));
        })();
    }
}
