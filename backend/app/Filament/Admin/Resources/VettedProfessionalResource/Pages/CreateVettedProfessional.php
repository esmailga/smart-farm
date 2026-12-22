<?php

namespace App\Filament\Admin\Resources\VettedProfessionalResource\Pages;

use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Services\Professionals;
use App\Filament\Admin\Resources\VettedProfessionalResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateVettedProfessional extends CreateRecord
{
    protected static string $resource = VettedProfessionalResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $type = $data['type'] instanceof ProfessionalType ? $data['type'] : ProfessionalType::from($data['type']);

        return ViewHealthCase::guard(fn () => app(Professionals::class)->vet(User::query()->findOrFail($data['user_id']), $type, [
            ...$data,
            'permissions' => VettedProfessionalResource::limitFromState($data['limit'] ?? []),
        ], auth()->user()));
    }
}
