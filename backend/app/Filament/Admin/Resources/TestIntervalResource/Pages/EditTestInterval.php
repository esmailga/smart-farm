<?php

namespace App\Filament\Admin\Resources\TestIntervalResource\Pages;

use App\Filament\Admin\Resources\TestIntervalResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTestInterval extends EditRecord
{
    protected static string $resource = TestIntervalResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    /** The crop, hidden for water, must not keep its old value. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return [...$data, 'crop_id' => $data['crop_id'] ?? null];
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
