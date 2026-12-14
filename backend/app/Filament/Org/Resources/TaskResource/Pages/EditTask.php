<?php

namespace App\Filament\Org\Resources\TaskResource\Pages;

use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Filament\Org\Resources\TaskResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditTask extends EditRecord
{
    protected static string $resource = TaskResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Task $task */
        $task = $this->getRecord();
        $data['assignee_ids'] = $task->assignees()->pluck('user_id')->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Task $record */
        /** @var User $user */
        $user = auth()->user();
        $record->update(collect($data)->only(['title', 'description', 'kind', 'land_unit_id', 'due_on'])->all());
        app(TaskBoard::class)->syncAssignees($record, array_values($this->form->getRawState()['assignee_ids'] ?? []), $user);
        app(TaskBoard::class)->refreshStatus($record);

        return $record;
    }
}
