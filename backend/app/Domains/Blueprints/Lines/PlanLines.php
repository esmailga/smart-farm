<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Farms\Support\TreeAge;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;

/**
 * Fertilization and irrigation plans: the notes and one line per line of the plan. The
 * plan's name, farm, sections, season and water sources are the client's own.
 *
 * Blueprints are written in both languages; a client's plan is written in its own.
 */
abstract class PlanLines extends BlueprintLines
{
    /** @var array<string, string> */
    private array $locales = [];

    public function source(BlueprintKind $kind, string $id): ?Model
    {
        return $this->find(PlanBlueprint::class, $id);
    }

    public function same(string $key, mixed $blueprint, mixed $client, ?BlueprintLink $link = null): bool
    {
        if ($blueprint === null || $client === null) {
            return self::normal($blueprint) === self::normal($client);
        }
        if ($key === 'notes') {
            return in_array($client, (array) $blueprint, true);
        }

        return $this->sameLine($key, $blueprint, $client, $link);
    }

    public function label(string $key, mixed $value): string
    {
        if ($key === 'notes') {
            return __('fields.notes');
        }

        return self::join([$this->subjectOf($value), $this->stage($value['growth_stage_id'] ?? null) ?? $this->noStage()]);
    }

    /**
     * @param  FertilizationPlan|IrrigationPlan  $subject
     */
    public function apply(Model $subject, BlueprintLink $link, array $values, array $sections = []): void
    {
        foreach ($values as $key => $value) {
            if ($key === 'notes') {
                $subject->update(['notes' => self::translated($value, $this->locale($subject))]);

                continue;
            }
            $lineId = substr($key, 5);
            if ($value === null) {
                $subject->lines()->where('blueprint_line_id', $lineId)->get()->each(fn (Model $line) => $line->delete());

                continue;
            }
            $this->applyLine($subject, $link, $lineId, $value, $sections);
        }
        $subject->touch();
    }

    /**
     * @param  array<string, mixed>  $blueprint
     * @param  array<string, mixed>  $client
     */
    abstract protected function sameLine(string $key, array $blueprint, array $client, ?BlueprintLink $link): bool;

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $sections
     */
    abstract protected function applyLine(FertilizationPlan|IrrigationPlan $plan, BlueprintLink $link, string $lineId, array $value, array $sections): void;

    /** What the line is about: the fertilizer or the way of watering. */
    abstract protected function subjectOf(mixed $value): ?string;

    abstract protected function noStage(): string;

    protected static function key(Model $line): string
    {
        return $line->getAttribute('blueprint_line_id') ? 'line:'.$line->getAttribute('blueprint_line_id') : 'own:'.$line->getKey();
    }

    /** @param array<string, mixed> $value */
    protected static function age(array $value): TreeAge
    {
        return new TreeAge($value['age_from'] ?? null, $value['age_to'] ?? null);
    }

    /** The language the client's plans are written in. */
    protected function locale(FertilizationPlan|IrrigationPlan $plan): string
    {
        return $this->locales[$plan->organization_id] ??= Organization::query()->whereKey($plan->organization_id)->value('default_locale') ?? app()->getLocale();
    }

    protected function nextSort(FertilizationPlan|IrrigationPlan $plan): int
    {
        return ((int) $plan->lines()->max('sort')) + 1;
    }
}
