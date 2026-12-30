<?php

namespace App\Filament\Org\Resources\FarmResource\Pages;

use App\Domains\Billing\Services\Trials;
use App\Domains\Farms\Models\Farm;
use App\Filament\Org\Resources\FarmResource;
use Filament\Resources\Pages\CreateRecord;
use Throwable;

class CreateFarm extends CreateRecord
{
    protected static string $resource = FarmResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return FarmResource::prepareMapData($data);
    }

    /** Every new farm starts with its free trial. */
    protected function afterCreate(): void
    {
        /** @var Farm $farm */
        $farm = $this->getRecord();
        try {
            app(Trials::class)->start($farm->fresh());
        } catch (Throwable $e) {
            report($e);
        }
    }
}
