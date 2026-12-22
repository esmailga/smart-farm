<?php

namespace App\Filament\Org\Resources\StockMovementResource\Pages;

use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\StockMovement;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Filament\Org\Resources\StockMovementResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Every entry goes through the ledger, which checks stock and keeps the average cost. */
class CreateStockMovement extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    protected static bool $canCreateAnother = true;

    protected function handleRecordCreation(array $data): Model
    {
        $type = $data['type'] === StockMovementResource::TRANSFER ? null : MovementType::from($data['type']);
        abort_unless(Gate::allows('enter', [StockMovement::class, $type]), 403);
        $ledger = app(InventoryLedger::class);
        $item = InventoryItem::query()->findOrFail($data['item_id']);
        $warehouse = Warehouse::query()->findOrFail($data['warehouse_id']);

        try {
            if ($data['type'] === StockMovementResource::TRANSFER) {
                return $ledger->transfer($warehouse, Warehouse::query()->findOrFail($data['to_warehouse_id']), $item, $data)['out'];
            }

            return $ledger->record($warehouse, $item, MovementType::from($data['type']), $data);
        } catch (ValidationException $e) {
            // Show the ledger's messages under the form fields.
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['data.'.$k => $m])->all());
        }
    }
}
