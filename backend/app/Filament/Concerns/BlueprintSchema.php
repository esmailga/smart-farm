<?php

namespace App\Filament\Concerns;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\PlanBlueprint;
use App\Domains\Blueprints\Services\DoseCalculator;
use App\Domains\Blueprints\Services\PlanStarter;
use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** What the fertilization and irrigation blueprint screens share, and how clients start a plan from one. */
final class BlueprintSchema
{
    /** @param list<Component> $line the fields of one line */
    public static function form(Schema $schema, array $line): Schema
    {
        return $schema->columns(2)->components([
            Section::make(__('sections.plan'))->columns(2)->columnSpanFull()->schema([
                TranslatableInputs::make('name')->columnSpanFull(),
                Select::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops())->required()->searchable()->live()
                    ->disabledOn('edit')->afterStateUpdated(fn ($set) => $set('crop_variety_id', null)),
                Select::make('crop_variety_id')->label(__('fields.variety'))->placeholder(__('fields.calendar_all_varieties'))
                    ->disabledOn('edit')->options(fn (Get $get) => CalendarSchema::varieties($get('crop_id'))),
                Toggle::make('is_active')->label(__('fields.blueprint_offered'))->helperText(__('fields.blueprint_offered_help'))->default(true)->columnSpanFull(),
                TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
            ]),
            Repeater::make('lines')->relationship()->label(__('fields.plan_lines'))->columnSpanFull()
                ->orderColumn('sort')->defaultItems(1)->addActionLabel(__('actions.add_plan_line'))->columns(3)->schema($line),
        ]);
    }

    /**
     * Years of the trees' life a line is for, on blueprints and on clients' plans.
     *
     * @return array{0: TextInput, 1: TextInput}
     */
    public static function ages(): array
    {
        return [
            TextInput::make('age_from')->label(__('fields.tree_age_from'))->helperText(__('fields.tree_age_help'))->placeholder(__('fields.tree_age_any'))
                ->integer()->minValue(1)->maxValue(200),
            TextInput::make('age_to')->label(__('fields.tree_age_to'))->placeholder(__('fields.tree_age_any'))->integer()->minValue(1)->maxValue(200)
                ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                    if (is_numeric($get('age_from')) && (int) $value < (int) $get('age_from')) {
                        $fail(__('validation.gte.numeric', ['attribute' => __('fields.tree_age_to'), 'value' => $get('age_from')]));
                    }
                }),
        ];
    }

    /**
     * A growth stage (or "all year") may repeat among watering lines only for trees of other
     * ages. It goes on a field that is always filled, since an empty stage is not validated.
     */
    public static function oneLinePerStage(): \Closure
    {
        return fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
            $key = fn (array $line): array => [($line['growth_stage_id'] ?? null) ?: null, (int) ($line['age_from'] ?? 0), (int) ($line['age_to'] ?? 0)];
            $own = $key(['growth_stage_id' => $get('growth_stage_id'), 'age_from' => $get('age_from'), 'age_to' => $get('age_to')]);
            if ($own !== [null, 0, 0] && collect((array) $get('../../lines'))->filter(fn (array $line) => $key($line) === $own)->count() > 1) {
                $fail(__('messages.watering_line_twice'));
            }
        };
    }

    /** Warns after a plan is worked out: lines without an amount, and trees no age line can count. */
    public static function amountsNotice(Notification $notice, FertilizationPlan|IrrigationPlan $plan, ?string $body = null): Notification
    {
        $missing = $plan instanceof FertilizationPlan ? $plan->lines()->doesntHave('amounts')->whereNull('age_from')->whereNull('age_to')->count() : 0;
        $aged = $plan->lines()->where(fn (Builder $q) => $q->whereNotNull('age_from')->orWhereNotNull('age_to'))->exists();
        $undated = $aged ? app(DoseCalculator::class)->withoutPlantingDate($plan) : 0;
        $warnings = array_filter([
            $missing > 0 ? __('messages.plan_amounts_missing', ['count' => $missing]) : null,
            $undated > 0 ? __('messages.plan_trees_without_date', ['count' => $undated]) : null,
        ]);
        $notice->body(implode(' ', array_filter([$body, ...$warnings])) ?: null);

        return $warnings !== [] ? $notice->warning()->persistent() : $notice->success();
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('variety')->withCount('lines'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereRaw('plan_blueprints.name::text ILIKE ?', ['%'.$search.'%'])),
                TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? '')
                    ->description(fn (PlanBlueprint $record) => $record->crop_variety_id ? (string) $record->variety?->name : __('fields.calendar_all_varieties')),
                TextColumn::make('lines_count')->label(__('fields.plan_lines')),
                IconColumn::make('is_active')->label(__('fields.blueprint_offered'))->boolean(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since(),
            ])
            ->filters([SelectFilter::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops())])
            ->recordActions([EditAction::make(), DeleteAction::make()->modalDescription(__('messages.blueprint_delete'))])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Header action of the clients' plan lists: write a plan from one of the platform's blueprints.
     *
     * @param  class-string<\Filament\Resources\Resource>  $resource
     * @param  \Closure(): array<string, string>  $farms  farms the member may write plans for
     */
    public static function startAction(BlueprintKind $kind, string $resource, \Closure $farms): Action
    {
        $sections = fn (Get $get): array => $kind === BlueprintKind::Fertilization && array_key_exists((string) $get('farm_id'), $farms())
            ? FertilizationPlanResource::sections($get('farm_id')) : [];
        $suggest = function (Get $get, $set) use ($kind): void {
            $blueprint = PlanBlueprint::query()->where('kind', $kind)->find($get('blueprint_id'));
            $set('sections', $blueprint && $get('farm_id')
                ? array_values(array_filter(app(DoseCalculator::class)->defaultSections($get('farm_id'), $blueprint->crop_id, $blueprint->crop_variety_id))) : []);
        };

        return Action::make('start_from_blueprint')->label(__('actions.start_from_blueprint'))->icon(Heroicon::OutlinedDocumentDuplicate)->color('gray')
            ->visible(fn () => $farms() !== [] && self::offered($kind)->exists())
            ->modalDescription(__('messages.blueprint_start'))
            ->modalSubmitActionLabel(__('actions.start_plan'))
            ->schema([
                Select::make('blueprint_id')->label(__('fields.blueprint'))->required()->searchable()->live()->afterStateUpdated($suggest)
                    ->options(function () use ($kind): array {
                        $crops = CalendarSchema::crops();

                        return self::offered($kind)->with('variety')->orderBy('created_at')->get()->mapWithKeys(fn (PlanBlueprint $b) => [
                            $b->id => implode(' · ', array_filter([$b->name, $crops[$b->crop_id] ?? null, $b->variety?->name])),
                        ])->all();
                    }),
                Select::make('farm_id')->label(__('fields.farm'))->options($farms)->required()->live()->afterStateUpdated($suggest)
                    ->in(fn () => array_keys($farms())),
                CheckboxList::make('sections')->label(__('fields.blueprint_sections'))->helperText(__('fields.blueprint_sections_help'))
                    ->columns(2)->options($sections)->visible(fn (Get $get) => $sections($get) !== [])->required(),
            ])
            ->action(function (array $data, $livewire) use ($kind, $resource, $farms): void {
                abort_unless(array_key_exists($data['farm_id'], $farms()), 403);
                $plan = app(PlanStarter::class)->start(
                    self::offered($kind)->findOrFail($data['blueprint_id']),
                    Farm::query()->findOrFail($data['farm_id']),
                    array_values($data['sections'] ?? []),
                );
                self::amountsNotice(Notification::make()->title(__('messages.plan_started')), $plan)->send();
                $livewire->redirect($resource::getUrl('edit', ['record' => $plan]));
            });
    }

    /** @return Builder<PlanBlueprint> */
    private static function offered(BlueprintKind $kind): Builder
    {
        return PlanBlueprint::query()->where('kind', $kind)->where('is_active', true);
    }
}
