<?php

namespace App\Filament\Org\Resources\BlueprintUpdateResource\Pages;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Services\BlueprintUpdates;
use App\Filament\Org\Resources\BlueprintUpdateResource;
use Filament\Resources\Pages\ListRecords;

class ListBlueprintUpdates extends ListRecords
{
    protected static string $resource = BlueprintUpdateResource::class;

    public function mount(): void
    {
        parent::mount();

        // Someone may have made the same change by hand since the blueprint changed.
        BlueprintUpdateResource::getEloquentQuery()->get()->each(fn (BlueprintLink $link) => app(BlueprintUpdates::class)->refresh($link));
    }

    public function getSubheading(): ?string
    {
        return __('blueprints.updates_help');
    }
}
