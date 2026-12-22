<?php

namespace App\Filament\Admin\Resources\ImageUploadResource\Pages;

use App\Filament\Admin\Resources\ImageUploadResource;
use Filament\Resources\Pages\ListRecords;

class ListImageUploads extends ListRecords
{
    protected static string $resource = ImageUploadResource::class;

    public function getSubheading(): string
    {
        return __('uploads.page_help');
    }
}
