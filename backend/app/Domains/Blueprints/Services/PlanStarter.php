<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Lines\BlueprintLines;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/** Writes a client's own plan from a blueprint. */
class PlanStarter
{
    public function __construct(private readonly BlueprintUpdates $updates) {}

    /** @param list<string> $sections where fertilizer is given; the sections with trees of the crop when empty */
    public function start(PlanBlueprint $blueprint, Farm $farm, array $sections = []): FertilizationPlan|IrrigationPlan
    {
        return DB::transaction(function () use ($blueprint, $farm, $sections): FertilizationPlan|IrrigationPlan {
            $locale = Organization::query()->findOrFail($farm->organization_id)->default_locale;
            /** @var FertilizationPlan|IrrigationPlan $plan */
            $plan = $blueprint->kind->model()::query()->create([
                'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'crop_id' => $blueprint->crop_id, 'crop_variety_id' => $blueprint->crop_variety_id,
                'name' => BlueprintLines::translated($blueprint->getTranslations('name'), $locale),
            ]);
            $link = $this->updates->link($plan, $blueprint);
            $lines = $blueprint->kind->lines();
            $lines->apply($plan, $link, $lines->blueprint($blueprint), $sections);
            $link->save();

            return $plan;
        });
    }
}
