<?php

namespace App\Filament\Engineer\Widgets;

use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Models\TaskAssignee;
use App\Filament\Org\Resources\TaskResource;
use App\Support\Localization\Locales;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Open tasks on the engineer's farms that are overdue or due in the next 7 days, oldest first. */
class TasksDue extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @return Builder<Task> */
    public static function tasks(): Builder
    {
        return TaskResource::getEloquentQuery()->where('status', TaskStatus::Open->value)
            ->where('due_on', '<=', tenant()->today()->addDays(7)->toDateString());
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('app.engineer_stats.tasks_heading'))
            ->query(fn (): Builder => static::tasks()->with(['farm', 'landUnit', 'assignees.user'])->orderBy('due_on'))
            ->columns([
                TextColumn::make('title')->label(__('fields.title'))->wrap()
                    ->description(fn (Task $record) => collect([$record->farm?->name, $record->landUnit?->name])->filter()->implode(' · ')),
                TextColumn::make('kind')->label(__('fields.task_kind'))->badge(),
                TextColumn::make('due_on')->label(__('fields.due_on'))->date()
                    ->color(fn (Task $record) => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('assignees')->label(__('fields.assignees'))->wrap()->placeholder(__('fields.unassigned'))
                    ->state(fn (Task $record) => $record->assignees->map(fn (TaskAssignee $a) => $a->user?->name)->filter()->implode(Locales::listSeparator())),
            ])
            ->recordUrl(fn (Task $record) => TaskResource::getUrl('edit', ['record' => $record]))
            ->paginated([10, 25])
            ->emptyStateHeading(__('app.engineer_stats.no_tasks'));
    }
}
