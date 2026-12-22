<?php

namespace App\Filament\Admin\Resources\ClientRecordResource\Pages;

use App\Filament\Admin\Resources\ClientRecordResource;
use Filament\Resources\Pages\ListRecords;

class ListClientRecords extends ListRecords
{
    protected static string $resource = ClientRecordResource::class;

    public function getSubheading(): ?string
    {
        return __('blueprints.client_records_help');
    }
}
