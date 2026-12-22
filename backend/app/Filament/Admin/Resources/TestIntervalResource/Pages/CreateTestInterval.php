<?php

namespace App\Filament\Admin\Resources\TestIntervalResource\Pages;

use App\Filament\Admin\Resources\TestIntervalResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTestInterval extends CreateRecord
{
    protected static string $resource = TestIntervalResource::class;

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
