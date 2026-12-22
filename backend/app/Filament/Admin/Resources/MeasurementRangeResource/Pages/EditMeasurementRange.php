<?php

namespace App\Filament\Admin\Resources\MeasurementRangeResource\Pages;

use App\Filament\Admin\Resources\MeasurementRangeResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMeasurementRange extends EditRecord
{
    protected static string $resource = MeasurementRangeResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    /** Fields hidden for this kind of test or measurement must not keep an old value. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return [...$data, 'crop_id' => $data['crop_id'] ?? null, 'method' => $data['method'] ?? null];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
