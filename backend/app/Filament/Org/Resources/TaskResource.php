<?php

namespace App\Filament\Org\Resources;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Domains\Tasks\Services\TaskBoard;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\TaskResource\Pages;
use App\Models\User;
use App\Support\Filament\PanelFarms;
use App\Support\Localization\Locales;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Tasks for owners, farm managers and supervisors: create, assign workers, follow progress
 * (each worker marks their own part done) and set who may create their own tasks.
 */
class TaskResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Task::class;

    protected static string $translationKey = 'task';

    protected static ?string $navigationGroupKey = 'operations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 0;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('farm_id', array_keys(static::manageableFarms()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('title')->label(__('fields.title'))->required()->maxLength(255)->columnSpanFull(),
            Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms())->required()->live()
                ->in(fn () => array_keys(static::manageableFarms()))->disabledOn('edit')
                ->afterStateUpdated(function ($set): void {
                    $set('land_unit_id', null);
                    $set('assignee_ids', []);
                }),
            Select::make('land_unit_id')->label(__('fields.section'))->placeholder(__('fields.whole_farm'))
                ->options(fn (Get $get) => FertilizationPlanResource::sections($get('farm_id'))),
            // Treatment and follow-up tasks come from signed prescriptions, sampling tasks from requested tests.
            Select::make('kind')->label(__('fields.task_kind'))->default(TaskKind::General)->required()->disabled(fn (?Task $record) => $record !== null && $record->kind->isManaged())
                ->options(fn (?Task $record) => collect(TaskKind::cases())
                    ->filter(fn (TaskKind $k) => ! $k->isManaged() || $record?->kind === $k)
                    ->mapWithKeys(fn (TaskKind $k) => [$k->value => $k->getLabel()])->all()),
            DatePicker::make('due_on')->label(__('fields.due_on'))->native(false),
            TextInput::make('repeat_every_days')->label(__('fields.repeat_every_days'))->helperText(__('fields.repeat_every_days_help'))
                ->integer()->minValue(1)->maxValue(365)->nullable(),
            Textarea::make('description')->label(__('fields.description'))->maxLength(5000)->columnSpanFull(),
            CheckboxList::make('assignee_ids')->label(__('fields.assignees'))->columnSpanFull()->columns(3)
                ->options(fn (Get $get) => static::workers($get('farm_id')))
                ->helperText(fn (Get $get) => $get('farm_id') && static::workers($get('farm_id')) === [] ? __('fields.no_workers') : null)
                ->dehydrated(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['farm', 'landUnit', 'assignees.user']))
            ->columns([
                TextColumn::make('title')->label(__('fields.title'))->searchable(['title', 'texts'])->wrap()
                    ->description(fn (Task $record) => collect([$record->farm?->name, $record->landUnit?->name])->filter()->implode(' · ')),
                TextColumn::make('kind')->label(__('fields.task_kind'))->badge(),
                TextColumn::make('due_on')->label(__('fields.due_on'))->date()->sortable()
                    ->color(fn (Task $record) => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('assignees')->label(__('fields.assignees'))->wrap()
                    ->state(fn (Task $record) => $record->assignees->map(fn (TaskAssignee $a) => ($a->completed_at ? '✓ ' : '').$a->user?->name)->implode(Locales::listSeparator()))
                    ->placeholder(__('fields.unassigned')),
                TextColumn::make('progress')->label(__('fields.progress'))
                    ->state(fn (Task $record) => $record->assignees->isEmpty() ? null
                        : __('fields.progress_count', ['done' => $record->assignees->whereNotNull('completed_at')->count(), 'total' => $record->assignees->count()])),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('source')->label(__('fields.task_source'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(TaskStatus::class)->default(TaskStatus::Open->value),
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms()),
                SelectFilter::make('kind')->label(__('fields.task_kind'))->options(TaskKind::class),
            ])
            ->recordActions([
                Action::make('cancel')->label(__('actions.cancel_task'))->icon(Heroicon::OutlinedXCircle)->color('gray')
                    ->visible(fn (Task $record) => $record->status === TaskStatus::Open && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->action(fn (Task $record) => $record->update(['status' => TaskStatus::Cancelled])),
                EditAction::make()->visible(fn (Task $record) => $record->status === TaskStatus::Open && Gate::allows('update', $record)),
                DeleteAction::make(),
            ])
            ->defaultSort('due_on');
    }

    /** Farm switch and per-worker switches for creating their own tasks. */
    public static function settingsAction(): Action
    {
        return Action::make('task_settings')->label(__('actions.task_settings'))->icon(Heroicon::OutlinedCog6Tooth)->color('gray')
            ->visible(fn () => static::manageableFarms() !== [])
            ->modalDescription(__('fields.own_tasks_help'))->modalSubmitActionLabel(__('filament-actions::edit.single.modal.actions.save.label'))
            ->fillForm(function (): array {
                $farmId = array_key_first(static::manageableFarms());

                return ['farm_id' => $farmId, ...static::settingsFor($farmId)];
            })
            ->schema([
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::manageableFarms())->required()->live()
                    ->in(fn () => array_keys(static::manageableFarms()))
                    ->afterStateUpdated(function ($state, $set): void {
                        foreach (static::settingsFor($state) as $key => $value) {
                            $set($key, $value);
                        }
                    }),
                Toggle::make('workers_create_tasks')->label(__('fields.workers_create_tasks'))->live()
                    ->helperText(__('fields.workers_create_tasks_help')),
                CheckboxList::make('allowed_workers')->label(__('fields.workers_allowed_own_tasks'))->columns(2)
                    ->options(fn (Get $get) => static::workers($get('farm_id')))
                    ->disabled(fn (Get $get) => (bool) $get('workers_create_tasks'))
                    ->helperText(fn (Get $get) => $get('workers_create_tasks') ? __('fields.workers_allowed_all') : null),
            ])
            ->action(function (array $data, TaskBoard $board): void {
                abort_unless(array_key_exists($data['farm_id'], static::manageableFarms()), 403);
                $farm = Farm::query()->findOrFail($data['farm_id']);
                $farm->update(['workers_create_tasks' => (bool) ($data['workers_create_tasks'] ?? false)]);
                if (! $farm->workers_create_tasks) {
                    $allowed = $data['allowed_workers'] ?? [];
                    foreach (array_keys(static::workers($farm->id)) as $userId) {
                        $board->setWorkerSwitch($farm, $userId, in_array($userId, $allowed, true) ? true : null);
                    }
                }
                Notification::make()->success()->title(__('messages.saved'))->send();
            });
    }

    /** @return array{workers_create_tasks: bool, allowed_workers: list<string>} */
    public static function settingsFor(?string $farmId): array
    {
        $farm = $farmId ? Farm::query()->find($farmId) : null;

        return [
            'workers_create_tasks' => (bool) $farm?->workers_create_tasks,
            'allowed_workers' => $farm ? DB::table('farm_user')->where('farm_id', $farm->id)->where('can_create_tasks', true)->pluck('user_id')->all() : [],
        ];
    }

    /** @return array<string, string> workers who can be given tasks on the farm */
    public static function workers(?string $farmId): array
    {
        $farm = $farmId ? Farm::query()->find($farmId) : null;

        return $farm ? app(TaskBoard::class)->workers($farm)->mapWithKeys(fn (User $u) => [$u->id => $u->name])->all() : [];
    }

    /** @return array<string, string> */
    public static function manageableFarms(): array
    {
        $user = auth()->user();

        return $user instanceof User ? Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => Gate::forUser($user)->allows('manageFarm', [Task::class, $farm]) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all() : [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTasks::route('/'),
            'create' => Pages\CreateTask::route('/create'),
            'edit' => Pages\EditTask::route('/{record}/edit'),
        ];
    }
}
