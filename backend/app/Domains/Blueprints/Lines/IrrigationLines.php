<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Models\PlanBlueprintLine;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Enums\IrrigationMethod;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use Illuminate\Database\Eloquent\Model;

class IrrigationLines extends PlanLines
{
    public function blueprint(Model $source): array
    {
        /** @var PlanBlueprint $source */
        return ['notes' => $source->getTranslations('notes')] + $source->lines()->get()->mapWithKeys(fn (PlanBlueprintLine $line) => [
            'line:'.$line->id => $this->values($line) + ['notes' => $line->getTranslations('notes')],
        ])->all();
    }

    public function client(Model $subject): array
    {
        /** @var IrrigationPlan $subject */
        return ['notes' => $subject->notes] + $subject->lines()->with('source')->get()->mapWithKeys(fn (IrrigationPlanLine $line) => [
            self::key($line) => $this->values($line) + ['notes' => $line->notes, 'source' => $line->source?->name],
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

        return self::join([
            IrrigationMethod::from($value['method'])->getLabel(),
            $this->stage($value['growth_stage_id'] ?? null) ?? $this->noStage(),
            isset($value['every_days']) ? __('history.every_days', ['days' => $value['every_days']]) : null,
            isset($value['litres_per_tree']) ? __('history.litres_per_tree', ['litres' => $value['litres_per_tree']]) : null,
            isset($value['litres_per_m2']) ? __('history.litres_per_m2', ['litres' => $value['litres_per_m2']]) : null,
            isset($value['hours']) ? __('history.hours', ['hours' => $value['hours']]) : null,
            $value['source'] ?? null,
            self::age($value)->label(),
            self::translated($value['notes'] ?? null),
        ]);
    }

    protected function sameLine(string $key, array $blueprint, array $client, ?BlueprintLink $link): bool
    {
        $notes = self::normal($blueprint['notes'] ?? null);
        unset($blueprint['notes'], $client['source']);
        $clientNotes = self::normal($client['notes'] ?? null);
        unset($client['notes']);

        return self::normal($blueprint) === self::normal($client)
            && ($notes === null ? $clientNotes === null : in_array($clientNotes, $notes, true));
    }

    protected function applyLine(FertilizationPlan|IrrigationPlan $plan, BlueprintLink $link, string $lineId, array $value, array $sections): void
    {
        $line = $plan->lines()->where('blueprint_line_id', $lineId)->first() ?? $plan->lines()->make(['blueprint_line_id' => $lineId, 'sort' => $this->nextSort($plan)]);
        $line->fill([
            'growth_stage_id' => $value['growth_stage_id'] ?? null, 'method' => $value['method'], 'every_days' => $value['every_days'] ?? null,
            'litres_per_tree' => $value['litres_per_tree'] ?? null, 'hours' => $value['hours'] ?? null,
            'litres_per_m2' => $value['litres_per_m2'] ?? null, 'age_from' => $value['age_from'] ?? null, 'age_to' => $value['age_to'] ?? null,
            'notes' => self::translated($value['notes'] ?? null, $this->locale($plan)),
        ])->save();
    }

    protected function subjectOf(mixed $value): ?string
    {
        return isset($value['method']) ? IrrigationMethod::from($value['method'])->getLabel() : null;
    }

    protected function noStage(): string
    {
        return __('fields.all_year');
    }

    /** @return array<string, mixed> */
    private function values(PlanBlueprintLine|IrrigationPlanLine $line): array
    {
        return [
            'growth_stage_id' => $line->growth_stage_id,
            'method' => $line->method instanceof IrrigationMethod ? $line->method->value : $line->method,
            'every_days' => $line->every_days,
            'litres_per_tree' => self::number($line->litres_per_tree),
            'litres_per_m2' => self::number($line->litres_per_m2),
            'hours' => self::number($line->hours),
            'age_from' => $line->age_from,
            'age_to' => $line->age_to,
        ];
    }
}
