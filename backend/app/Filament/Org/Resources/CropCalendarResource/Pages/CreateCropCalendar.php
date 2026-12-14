<?php

namespace App\Filament\Org\Resources\CropCalendarResource\Pages;

use App\Filament\Org\Resources\CropCalendarResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateCropCalendar extends CreateRecord
{
    protected static string $resource = CropCalendarResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $farm = $data['farm_id'] ?? null;
        if (($farm === null && ! CropCalendarResource::canManageOrganizationCalendars())
            || ($farm !== null && ! array_key_exists($farm, CropCalendarResource::farmOptions()))) {
            throw ValidationException::withMessages(['data.farm_id' => __('messages.calendar_farm_not_allowed')]);
        }
        $data['organization_id'] = tenant()->getTenantKey();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
