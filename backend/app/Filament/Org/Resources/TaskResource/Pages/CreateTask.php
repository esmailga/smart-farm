<?php

namespace App\Filament\Org\Resources\TaskResource\Pages;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tasks\Services\TaskBoard;
use App\Filament\Org\Resources\TaskResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateTask extends CreateRecord
{
    protected static string $resource = TaskResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = auth()->user();
        $farm = Farm::query()->findOrFail($data['farm_id']);
        $assignees = $this->form->getRawState()['assignee_ids'] ?? [];

        return app(TaskBoard::class)->create($farm, $farm->organization_id, $data, array_values($assignees), $user);
    }
}
