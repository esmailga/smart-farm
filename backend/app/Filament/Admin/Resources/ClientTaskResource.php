<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientTaskResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only view of tasks across all organizations. */
class ClientTaskResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = Task::class;

    protected static ?string $slug = 'client-tasks';

    protected static string $translationKey = 'client_task';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNull('tasks.deleted_at')
            ->with(['organization', 'farm', 'landUnit', 'assignees.user']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label(__('fields.title'))->searchable(['title', 'texts'])->wrap()
                    ->description(fn (Task $record) => collect([$record->farm?->name, $record->landUnit?->name])->filter()->implode(' · ')),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('kind')->label(__('fields.task_kind'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('due_on')->label(__('fields.due_on'))->date()->sortable(),
                TextColumn::make('completed_at')->label(__('fields.completed_at'))->dateTime()->placeholder('—')->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                self::farmFilter(),
                SelectFilter::make('status')->label(__('fields.status'))->options(TaskStatus::class),
                SelectFilter::make('kind')->label(__('fields.task_kind'))->options(TaskKind::class),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('title')->label(__('fields.title'))->columnSpanFull(),
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextEntry::make('landUnit.name')->label(__('fields.section'))->placeholder(__('fields.whole_farm')),
                TextEntry::make('kind')->label(__('fields.task_kind'))->badge(),
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('source')->label(__('fields.task_source'))->badge(),
                TextEntry::make('due_on')->label(__('fields.due_on'))->date()->placeholder('—'),
                TextEntry::make('completed_at')->label(__('fields.completed_at'))->dateTime()->placeholder('—'),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('fields.assignees'))->schema([
                RepeatableEntry::make('assignees')->label(__('fields.assignees'))->hiddenLabel()->placeholder(__('fields.unassigned'))
                    ->state(fn (Task $record) => $record->assignees()->with('user')->get()->map(fn (TaskAssignee $a) => [
                        'name' => $a->user?->name ?? '—',
                        'done' => $a->completed_at?->toDateTimeString() ?? '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.user')),
                        TableColumn::make(__('fields.completed_at')),
                    ])
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('done'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientTasks::route('/'),
            'view' => Pages\ViewClientTask::route('/{record}'),
        ];
    }
}
