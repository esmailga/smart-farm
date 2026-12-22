<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Enums\DoseBasis;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Models\PlanBlueprintLine;
use App\Domains\Blueprints\Services\DoseCalculator;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Reference\Services\UnitConverter;
use App\Filament\Concerns\InventorySchema;
use Illuminate\Database\Eloquent\Model;

/**
 * A blueprint gives a dose per tree or per hectare; the client's plan has the amount for each
 * section, worked out from its trees or area. Those amounts are remembered on the link, so a
 * line counts as changed when a person changed it, not when trees were planted since.
 */
class FertilizationLines extends PlanLines
{
    public function __construct(private readonly DoseCalculator $doses, private readonly UnitConverter $units) {}

    public function blueprint(Model $source): array
    {
        /** @var PlanBlueprint $source */
        return ['notes' => $source->getTranslations('notes')] + $source->lines()->get()->mapWithKeys(fn (PlanBlueprintLine $line) => [
            'line:'.$line->id => [
                'growth_stage_id' => $line->growth_stage_id,
                'method' => $line->method,
                'product' => $line->getTranslations('product'),
                'quantity' => self::number($line->quantity),
                'unit' => $line->unit,
                'basis' => $line->basis?->value,
                'timing' => $line->getTranslations('timing'),
                'every_days' => $line->every_days,
                'age_from' => $line->age_from,
                'age_to' => $line->age_to,
                'notes' => $line->getTranslations('notes'),
            ],
        ])->all();
    }

    public function client(Model $subject): array
    {
        /** @var FertilizationPlan $subject */
        return ['notes' => $subject->notes] + $subject->lines()->with(['item', 'amounts.landUnit'])->get()->mapWithKeys(fn (FertilizationPlanLine $line) => [
            self::key($line) => [
                'growth_stage_id' => $line->growth_stage_id,
                'method' => $line->method->value,
                'product' => $line->item?->name,
                'timing' => $line->timing,
                'every_days' => $line->every_days,
                'age_from' => $line->age_from,
                'age_to' => $line->age_to,
                'notes' => $line->notes,
                'amounts' => self::amounts($line),
                'sections' => $line->amounts->mapWithKeys(fn (FertilizationPlanAmount $a) => [$a->land_unit_id ?? '' => $a->landUnit?->name])->all(),
            ],
        ])->all();
    }

    public function text(string $key, mixed $value): ?string
    {
        if (self::normal($value) === null) {
            return null;
        }
        if ($key === 'notes') {
            return self::translated($value);
        }
        $amount = array_key_exists('amounts', $value)
            ? self::join(collect($value['amounts'])->map(fn (array $a, string $unit) => self::join([
                $value['sections'][$unit] ?? __('fields.whole_farm'), InventorySchema::quantity($a[0], $a[1]),
            ], ': '))->values()->all(), app()->getLocale() === 'ar' ? '، ' : ', ')
            : InventorySchema::quantity($value['quantity'], $value['unit']).' '.DoseBasis::from($value['basis'])->getLabel();

        return self::join([
            self::translated($value['product'] ?? null),
            ApplicationMethod::from($value['method'])->getLabel(),
            $this->stage($value['growth_stage_id'] ?? null) ?? $this->noStage(),
            $amount !== '' ? $amount : __('blueprints.no_amount'),
            self::translated($value['timing'] ?? null),
            isset($value['every_days']) ? __('history.every_days', ['days' => $value['every_days']]) : null,
            self::age($value)->label(),
            self::translated($value['notes'] ?? null),
        ]);
    }

    protected function sameLine(string $key, array $blueprint, array $client, ?BlueprintLink $link): bool
    {
        $applied = $link?->applied[$key] ?? null;
        $text = fn (string $field): bool => self::normal($blueprint[$field] ?? null) === null
            ? self::normal($client[$field] ?? null) === null
            : in_array(mb_strtolower((string) ($client[$field] ?? '')), array_map(mb_strtolower(...), array_values($blueprint[$field])), true);

        return $applied !== null
            && ($blueprint['growth_stage_id'] ?? null) === ($client['growth_stage_id'] ?? null)
            && $blueprint['method'] === $client['method']
            && collect(['every_days', 'age_from', 'age_to'])->every(fn (string $field) => ($blueprint[$field] ?? null) === ($client[$field] ?? null))
            && $text('product') && $text('timing') && $text('notes')
            && self::normal($applied['dose']) === self::normal(self::dose($blueprint))
            && self::normal($applied['amounts']) === self::normal($client['amounts']);
    }

    protected function applyLine(FertilizationPlan|IrrigationPlan $plan, BlueprintLink $link, string $lineId, array $value, array $sections): void
    {
        /** @var FertilizationPlan $plan */
        /** @var FertilizationPlanLine|null $line */
        $line = $plan->lines()->with('amounts')->where('blueprint_line_id', $lineId)->first();
        $sections = $sections !== [] ? $sections : $this->sections($plan, $line);
        $line ??= $plan->lines()->make(['blueprint_line_id' => $lineId, 'sort' => $this->nextSort($plan)]);
        $line->fill([
            'growth_stage_id' => $value['growth_stage_id'] ?? null, 'method' => $value['method'], 'item_id' => $this->item($plan, $value)->id,
            'timing' => self::translated($value['timing'] ?? null, $this->locale($plan)),
            'every_days' => $value['every_days'] ?? null, 'age_from' => $value['age_from'] ?? null, 'age_to' => $value['age_to'] ?? null,
            'notes' => self::translated($value['notes'] ?? null, $this->locale($plan)),
        ])->save();

        $this->work($plan, $link, $line, self::dose($value), $sections);
    }

    /**
     * Works the amounts out again from the trees and areas there are now, after trees were
     * planted, removed or grew into another age. Lines a person changed or added are left.
     *
     * @return array{updated: int, left: int}
     */
    public function recalculate(FertilizationPlan $plan, ?BlueprintLink $link): array
    {
        $result = ['updated' => 0, 'left' => 0];
        foreach ($plan->lines()->with('amounts')->get() as $line) {
            $applied = $line->blueprint_line_id ? ($link?->applied['line:'.$line->blueprint_line_id] ?? null) : null;
            $before = self::normal(self::amounts($line));
            if ($link === null || ! isset($applied['dose']) || self::normal($applied['amounts']) !== $before) {
                $result['left']++;

                continue;
            }
            // Sections that had none of the line's trees when it was worked out are looked at again.
            $sections = isset($applied['sections'])
                ? array_map(fn (string $id) => $id === '' ? null : $id, $applied['sections'])
                : $this->sections($plan, $line);
            $sections = in_array(null, $sections, true) ? $sections
                : array_values(array_unique([...$sections, ...array_filter($this->doses->defaultSections($plan->farm_id, $plan->crop_id, $plan->crop_variety_id))]));
            $this->work($plan, $link, $line, $applied['dose'], $sections);
            $result['updated'] += self::normal(self::amounts($line)) === $before ? 0 : 1;
        }
        $link?->save();

        return $result;
    }

    /**
     * Writes the line's amounts and remembers them. A section keeps its row, since records
     * may point at it.
     *
     * @param  array<string, mixed>  $dose
     * @param  list<string|null>  $sections
     */
    private function work(FertilizationPlan $plan, BlueprintLink $link, FertilizationPlanLine $line, array $dose, array $sections): void
    {
        $amounts = $this->doses->amounts($plan, $sections, (float) $dose['quantity'], $dose['unit'], DoseBasis::from($dose['basis']), $line->age());
        $current = $line->amounts()->get()->keyBy(fn (FertilizationPlanAmount $a) => $a->land_unit_id ?? '');
        foreach ($amounts as $amount) {
            $row = $current->pull($amount['land_unit_id'] ?? '');
            $row ? $row->update($amount) : $line->amounts()->create($amount);
        }
        $current->each(fn (FertilizationPlanAmount $a) => $a->delete());

        $link->applied = [...$link->applied ?? [], 'line:'.$line->blueprint_line_id => [
            'dose' => $dose, 'amounts' => self::amounts($line->load('amounts')), 'sections' => array_map(fn (?string $id) => $id ?? '', $sections),
        ]];
    }

    protected function subjectOf(mixed $value): ?string
    {
        return self::translated($value['product'] ?? null);
    }

    protected function noStage(): string
    {
        return __('fields.no_stage');
    }

    /**
     * Sections the line covers now, else those of the plan's other lines, else those with trees.
     *
     * @return list<string|null>
     */
    private function sections(FertilizationPlan $plan, ?FertilizationPlanLine $line): array
    {
        $current = $line?->amounts->pluck('land_unit_id')->all() ?? [];
        if ($current === []) {
            $current = FertilizationPlanAmount::query()->whereIn('fertilization_plan_line_id', $plan->lines()->select('id'))->distinct()->pluck('land_unit_id')->all();
        }

        return $current !== [] ? array_values($current) : $this->doses->defaultSections($plan->farm_id, $plan->crop_id, $plan->crop_variety_id);
    }

    /**
     * The client's own stock item for the product, added when it has none by that name.
     *
     * @param  array<string, mixed>  $value
     */
    private function item(FertilizationPlan $plan, array $value): InventoryItem
    {
        $dimension = $this->units->unit($value['unit'])->dimension;
        $names = array_map(fn (string $name) => mb_strtolower(trim($name)), array_values(array_filter($value['product'])));

        return InventoryItem::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('organization_id', $plan->organization_id)->where('type', ItemType::Fertilizer)->where('dimension', $dimension)
            ->get()->sortByDesc('is_active')->first(fn (InventoryItem $item) => in_array(mb_strtolower(trim($item->name)), $names, true))
            ?? InventoryItem::query()->create([
                'organization_id' => $plan->organization_id, 'type' => ItemType::Fertilizer, 'dimension' => $dimension,
                'name' => self::translated($value['product'], $this->locale($plan)), 'default_unit' => $dimension->baseUnitCode(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function dose(array $value): array
    {
        return ['quantity' => $value['quantity'], 'unit' => $value['unit'], 'basis' => $value['basis']];
    }

    /** @return array<string, array{string|null, string}> section id ("" for the whole farm) => amount and unit */
    private static function amounts(FertilizationPlanLine $line): array
    {
        return $line->amounts->mapWithKeys(fn (FertilizationPlanAmount $a) => [$a->land_unit_id ?? '' => [self::number($a->quantity), $a->unit]])->all();
    }
}
