<?php

namespace App\Filament\Org\Resources;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\AmountSuggestions;
use App\Domains\Analysis\Services\NutrientOverlap;
use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Lines\FertilizationLines;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Season;
use App\Domains\Fertilization\Enums\ApplicationMethod;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Filament\Concerns\BlueprintSchema;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\InventorySchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\FertilizationPlanResource\Pages;
use App\Models\User;
use App\Support\Filament\Lines;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Fertilization plans: for a crop on a farm, each line is a fertilizer, a method and a time
 * (crop calendar stage), with a fixed amount for each section, or for the whole farm when it
 * has no sections. Approval by an agricultural doctor or engineer can be added at any time.
 */
class FertilizationPlanResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = FertilizationPlan::class;

    protected static string $translationKey = 'fertilization_plan';

    protected static ?string $navigationGroupKey = 'operations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        $ids = array_keys(static::visibleFarms());

        return parent::getEloquentQuery()->whereIn('farm_id', $ids);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            static::waitingSuggestions(),
            static::overlapWarning(),
            Section::make(__('sections.plan'))->columns(2)->columnSpanFull()->schema([
                TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms())->required()->live()
                    ->in(fn () => array_keys(static::manageableFarms()))->disabledOn('edit')
                    ->afterStateUpdated(fn ($set) => $set('season_id', null)),
                Select::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops())->required()->searchable()->live()
                    ->afterStateUpdated(fn ($set) => $set('crop_variety_id', null)),
                Select::make('crop_variety_id')->label(__('fields.variety'))->placeholder(__('fields.calendar_all_varieties'))
                    ->options(fn (Get $get) => CalendarSchema::varieties($get('crop_id'))),
                Select::make('season_id')->label(__('fields.season'))->placeholder(__('fields.any_season'))
                    ->options(fn (Get $get) => $get('farm_id') ? Season::query()->where(fn ($q) => $q->where('farm_id', $get('farm_id'))->orWhereNull('farm_id'))
                        ->orderByDesc('starts_on')->pluck('name', 'id')->all() : []),
                Toggle::make('is_active')->label(__('fields.is_active'))->default(true)->inline(false),
                Toggle::make('auto_tasks')->label(__('fields.auto_tasks'))->default(true)->inline(false)
                    ->helperText(__('fields.auto_tasks_help')),
                Textarea::make('notes')->label(__('fields.notes'))->maxLength(5000)->columnSpanFull(),
            ]),
            Repeater::make('lines')->relationship()->label(__('fields.plan_lines'))->columnSpanFull()
                ->orderColumn('sort')->defaultItems(1)->addActionLabel(__('actions.add_plan_line'))->columns(4)
                ->itemLabel(fn (array $state) => isset($state['item_id']) ? InventoryItem::query()->find($state['item_id'])?->name : null)
                ->schema([
                    Select::make('item_id')->label(__('fields.fertilizer'))->required()->searchable()->live()
                        ->options(fn () => static::fertilizers())
                        ->helperText(fn () => static::fertilizers() === [] ? __('fields.no_fertilizers') : null),
                    Select::make('method')->label(__('fields.application_method'))->options(ApplicationMethod::class)->required(),
                    Select::make('growth_stage_id')->label(__('fields.growth_stage'))->placeholder(__('fields.no_stage'))
                        ->options(fn (Get $get) => CalendarSchema::stages($get('../../crop_id'))),
                    TextInput::make('timing')->label(__('fields.timing'))->maxLength(255)->placeholder(__('fields.timing_hint')),
                    TextInput::make('every_days')->label(__('fields.repeat_every'))->helperText(__('fields.repeat_every_help'))->placeholder(__('fields.repeat_once'))
                        ->integer()->minValue(1)->maxValue(365),
                    ...BlueprintSchema::ages(),
                    Repeater::make('amounts')->relationship()->label(__('fields.plan_amounts'))->helperText(__('fields.plan_amounts_help'))->columnSpanFull()
                        ->defaultItems(1)->addActionLabel(__('actions.add_section_amount'))->columns(3)
                        ->schema([
                            Select::make('land_unit_id')->label(__('fields.section'))
                                ->options(fn (Get $get) => static::sections($get('../../../../farm_id')))
                                ->placeholder(__('fields.whole_farm'))
                                ->required(fn (Get $get) => static::sections($get('../../../../farm_id')) !== [])
                                ->distinct(),
                            TextInput::make('quantity')->label(__('fields.quantity'))->numeric()->required()->minValue(0.000001),
                            Select::make('unit')->label(__('fields.unit'))->required()
                                ->options(fn (Get $get) => InventorySchema::units(InventoryItem::query()->find($get('../../item_id'))?->dimension?->value)),
                        ]),
                    Textarea::make('notes')->label(__('fields.notes'))->rows(2)->maxLength(2000)->columnSpanFull(),
                ]),
        ]);
    }

    /** Links to the tests whose suggested amounts for this plan wait for a decision. */
    public static function waitingSuggestions(): Callout
    {
        $tests = fn (?FertilizationPlan $record): array => $record?->farm !== null && Gate::allows('viewFarm', [LabTest::class, $record->farm])
            && app(AmountSuggestions::class)->available($record->farm) ? app(AmountSuggestions::class)->waitingFor($record)->all() : [];

        return Callout::make(__('sections.suggestions_waiting'))->info()->columnSpanFull()->key('suggestions_waiting')
            ->visible(fn (?FertilizationPlan $record) => $tests($record) !== [])
            ->footer(fn (?FertilizationPlan $record) => array_map(fn (LabTest $test) => Action::make('open_test_'.str_replace('-', '', $test->id))->link()
                ->label($test->kind->getLabel()." · \u{2068}{$test->place()}\u{2069} · ".$test->sampled_on?->translatedFormat('j F Y'))
                ->url(LabTestResource::getUrl('view', ['record' => $test])), $tests($record)));
    }

    /** The same nutrient is also being given by a doctor's prescription (from the saved plan). */
    public static function overlapWarning(): Callout
    {
        $found = fn (?FertilizationPlan $record): array => $record ? app(NutrientOverlap::class)->forPlan($record) : [];

        return Callout::make(__('sections.same_nutrient_twice'))->warning()->columnSpanFull()->key('nutrient_overlap')
            ->visible(fn (?FertilizationPlan $record) => $found($record) !== [])
            ->description(fn (?FertilizationPlan $record) => Lines::html($found($record)));
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'variety'])->withCount('lines'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()
                    ->description(fn (FertilizationPlan $record) => $record->farm?->name),
                TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? '')
                    ->description(fn (FertilizationPlan $record) => $record->crop_variety_id ? (string) $record->variety?->name : null),
                TextColumn::make('lines_count')->label(__('fields.plan_lines')),
                TextColumn::make('approval')->label(__('fields.approval'))->badge()
                    ->state(fn (FertilizationPlan $record) => __('enums.approval_state.'.$record->approvalState()))
                    ->color(fn (FertilizationPlan $record) => match ($record->approvalState()) {
                        'approved' => 'success', 'changed' => 'warning', default => 'gray',
                    }),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->filters([
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::visibleFarms()),
            ])
            ->recordActions([static::approveAction(), static::taskAction(), EditAction::make(), DeleteAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    public static function approveAction(): Action
    {
        return Action::make('approve')
            ->label(fn (FertilizationPlan $record) => $record->approvalState() === 'approved' ? __('actions.approve_again') : __('actions.approve'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(fn (FertilizationPlan $record) => $record->approvalState() !== 'approved' && Gate::allows('approve', $record))
            ->schema([static::overlapWarning(), Textarea::make('approval_note')->label(__('fields.approval_note'))->maxLength(2000)])
            ->action(function (FertilizationPlan $record, array $data): void {
                /** @var User $user */
                $user = auth()->user();
                $record->approve($user, $data['approval_note'] ?? null);
                Notification::make()->success()->title(__('messages.plan_approved'))->send();
            });
    }

    /** Works the amounts out again from the trees and areas there are now, for lines nobody changed by hand. */
    public static function recalculateAction(): Action
    {
        return Action::make('recalculate')->label(__('actions.recalculate_amounts'))->icon(Heroicon::OutlinedCalculator)->color('gray')
            ->visible(fn (FertilizationPlan $record) => Gate::allows('update', $record) && static::blueprintLink($record) !== null)
            ->requiresConfirmation()->modalDescription(__('messages.recalculate_amounts_help'))
            ->action(function (FertilizationPlan $record, $livewire): void {
                $result = DB::transaction(fn () => app(FertilizationLines::class)->recalculate($record, static::blueprintLink($record)));
                BlueprintSchema::amountsNotice(Notification::make()->title(__('messages.amounts_recalculated')), $record,
                    __('messages.amounts_recalculated_counts', ['updated' => $result['updated'], 'left' => $result['left']]))->send();
                $livewire->redirect(static::getUrl('edit', ['record' => $record]));
            });
    }

    private static function blueprintLink(FertilizationPlan $plan): ?BlueprintLink
    {
        return BlueprintLink::query()->where('kind', BlueprintKind::Fertilization)->where('subject_id', $plan->id)->first();
    }

    /** Creates a task for one line of the plan now (the same task as the automatic one, if it exists). */
    public static function taskAction(): Action
    {
        return Action::make('create_task')->label(__('actions.create_task'))->icon(Heroicon::OutlinedClipboardDocumentCheck)->color('gray')
            ->visible(fn (FertilizationPlan $record) => Gate::allows('manageFarm', [Task::class, $record->farm]))
            ->schema(fn (FertilizationPlan $record) => [
                Select::make('line_id')->label(__('fields.plan_line'))->required()
                    ->options($record->lines()->with(['item', 'stage'])->get()->mapWithKeys(fn (FertilizationPlanLine $line) => [
                        $line->id => trim($line->item?->name.' · '.$line->method->getLabel().($line->schedule() !== '' ? ' · '.$line->schedule() : '')),
                    ])->all()),
                DatePicker::make('due_on')->label(__('fields.due_on'))->native(false)->default(fn () => tenant()->today()),
                CheckboxList::make('assignees')->label(__('fields.assignees'))->columns(2)
                    ->options(TaskResource::workers($record->farm_id)),
            ])
            ->action(function (FertilizationPlan $record, array $data, TaskBoard $board): void {
                /** @var User $user */
                $user = auth()->user();
                $line = $record->lines()->findOrFail($data['line_id']);
                $board->forPlanLine($line, $user, array_values($data['assignees'] ?? []), $data['due_on'] ?? null);
                Notification::make()->success()->title(__('messages.task_created'))->send();
            });
    }

    /** @return array<string, string> fertilizers in stock items */
    public static function fertilizers(): array
    {
        return InventoryItem::query()->where('type', ItemType::Fertilizer)->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<string, string> sections of a farm */
    public static function sections(?string $farmId): array
    {
        return $farmId ? LandUnit::query()->where('farm_id', $farmId)->orderBy('sort')->orderBy('name')->pluck('name', 'id')->all() : [];
    }

    /** @return array<string, string> */
    public static function manageableFarms(): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('manageFarm', [FertilizationPlan::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    /** @return array<string, string> */
    public static function visibleFarms(): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('viewFarm', [FertilizationPlan::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFertilizationPlans::route('/'),
            'create' => Pages\CreateFertilizationPlan::route('/create'),
            'edit' => Pages\EditFertilizationPlan::route('/{record}/edit'),
        ];
    }
}
