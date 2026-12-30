<?php

namespace App\Filament\Admin\Resources\OrganizationResource\RelationManagers;

use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Filament\Admin\Resources\ClientTaskResource;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Read-only list of an organization's tasks. */
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.task.plural');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with(['farm', 'landUnit']))
            ->columns([
                TextColumn::make('title')->label(__('fields.title'))->searchable(['title', 'texts'])->wrap(),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('kind')->label(__('fields.task_kind'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('due_on')->label(__('fields.due_on'))->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('fields.status'))->options(TaskStatus::class),
                SelectFilter::make('kind')->label(__('fields.task_kind'))->options(TaskKind::class),
            ])
            ->recordActions([
                Action::make('view')->label(__('actions.view'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (Task $record) => ClientTaskResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
