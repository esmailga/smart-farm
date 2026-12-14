<?php

namespace App\Filament\Org\Resources\StockMovementResource\Pages;

use App\Filament\Org\Resources\StockMovementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    protected static string $resource = StockMovementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
