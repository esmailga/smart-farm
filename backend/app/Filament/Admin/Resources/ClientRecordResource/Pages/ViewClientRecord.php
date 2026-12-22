<?php

namespace App\Filament\Admin\Resources\ClientRecordResource\Pages;

use App\Domains\Blueprints\Models\ClientRecord;
use App\Filament\Admin\Resources\ClientRecordResource;
use Filament\Resources\Pages\ViewRecord;

class ViewClientRecord extends ViewRecord
{
    protected static string $resource = ClientRecordResource::class;

    public function getTitle(): string
    {
        /** @var ClientRecord $record */
        $record = $this->getRecord();

        return ClientRecordResource::title($record);
    }
}
