<?php

namespace App\Filament\Admin\Resources\CropResource\Pages;

use App\Filament\Admin\Resources\CropResource;
use App\Filament\Concerns\AnnouncesBlueprint;
use Filament\Resources\Pages\EditRecord;

class EditCrop extends EditRecord
{
    use AnnouncesBlueprint;

    protected static string $resource = CropResource::class;
}
