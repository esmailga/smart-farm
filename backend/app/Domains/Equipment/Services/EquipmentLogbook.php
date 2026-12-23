<?php

namespace App\Domains\Equipment\Services;

use App\Domains\Equipment\Enums\MaintenanceKind;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\EquipmentHourReading;
use App\Domains\Equipment\Models\MaintenanceLog;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tenancy\Models\Organization;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Hour meter readings and maintenance jobs for a machine. */
class EquipmentLogbook
{
    public function __construct(
        private readonly InventoryLedger $ledger,
        private readonly ServiceReminders $reminders,
    ) {}

    /** @param array{hours: numeric, read_at?: string|null, notes?: string|null} $data */
    public function recordReading(Equipment $equipment, array $data): EquipmentHourReading
    {
        if (! $equipment->tracks_hours) {
            throw ValidationException::withMessages(['hours' => __('messages.equipment_no_hours')]);
        }
        $hours = $this->hours($data['hours'] ?? null, 'hours');
        if ($hours < (float) $equipment->current_hours) {
            throw ValidationException::withMessages(['hours' => __('messages.equipment_hours_lower', ['hours' => $this->format((float) $equipment->current_hours)])]);
        }

        $reading = DB::transaction(function () use ($equipment, $data, $hours): EquipmentHourReading {
            $reading = EquipmentHourReading::query()->create([
                'organization_id' => $equipment->organization_id,
                'equipment_id' => $equipment->id,
                'hours' => $hours,
                'read_at' => Carbon::parse($data['read_at'] ?? now()),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $equipment->forceFill(['current_hours' => $hours])->save();

            return $reading;
        });
        $this->reminders->check($equipment->refresh());

        return $reading;
    }

    /**
     * Parts are taken from stock at the warehouse's average cost and added to the job's cost.
     *
     * @param array{
     *     kind: string|MaintenanceKind, performed_on: string, hours?: numeric|null, resets_service?: bool, performed_by?: string|null,
     *     description?: string|null, labor_cost?: numeric|null,
     *     parts?: list<array{item_id: string, warehouse_id: string, quantity: numeric, unit: string}>
     * } $data
     */
    public function recordMaintenance(Equipment $equipment, array $data): MaintenanceLog
    {
        $kind = $data['kind'] instanceof MaintenanceKind ? $data['kind'] : MaintenanceKind::from($data['kind']);
        $performedOn = Carbon::parse($data['performed_on']);
        if ($performedOn->isAfter(Organization::query()->findOrFail($equipment->organization_id)->today())) {
            throw ValidationException::withMessages(['performed_on' => __('messages.date_in_future')]);
        }
        $hours = ($data['hours'] ?? null) === null || $data['hours'] === '' ? null : $this->hours($data['hours'], 'hours');
        if ($hours !== null && ! $equipment->tracks_hours) {
            $hours = null;
        }
        $resets = $equipment->tracks_hours && (bool) ($data['resets_service'] ?? $kind === MaintenanceKind::Service);

        $log = DB::transaction(function () use ($equipment, $data, $kind, $performedOn, $hours, $resets): MaintenanceLog {
            $partsCost = BigDecimal::zero();
            $parts = [];
            foreach (array_values($data['parts'] ?? []) as $i => $part) {
                $warehouse = $this->warehouse($equipment, $part['warehouse_id'] ?? null, "parts.{$i}.warehouse_id");
                $item = InventoryItem::query()->where('organization_id', $equipment->organization_id)->find($part['item_id'] ?? null)
                    ?? throw ValidationException::withMessages(["parts.{$i}.item_id" => __('validation.exists', ['attribute' => __('fields.item')])]);
                $movement = $this->ledger->record($warehouse, $item, MovementType::Usage, [
                    'quantity' => $part['quantity'] ?? null,
                    'unit' => $part['unit'] ?? $item->default_unit,
                    'farm_id' => $equipment->farm_id ?? $warehouse->farm_id,
                    'occurred_at' => $performedOn->copy()->setTimeFrom(now()),
                    'equipment_id' => $equipment->id,
                    'notes' => $equipment->name,
                ], "parts.{$i}.quantity");
                $cost = BigDecimal::of((string) ($movement->total_cost ?? '0'));
                $partsCost = $partsCost->plus($cost);
                $parts[] = [
                    'organization_id' => $equipment->organization_id,
                    'item_id' => $item->id,
                    'warehouse_id' => $warehouse->id,
                    'stock_movement_id' => $movement->id,
                    'quantity' => $movement->quantity,
                    'unit' => $movement->unit,
                    'cost' => (string) $cost->toScale(2, RoundingMode::HalfUp),
                ];
            }

            $labor = BigDecimal::of((string) (($data['labor_cost'] ?? null) ?: '0'));
            if ($labor->isNegative()) {
                throw ValidationException::withMessages(['labor_cost' => __('validation.min.numeric', ['attribute' => __('fields.labor_cost'), 'min' => 0])]);
            }

            /** @var Organization $organization */
            $organization = Organization::query()->findOrFail($equipment->organization_id);
            $log = MaintenanceLog::query()->create([
                'organization_id' => $equipment->organization_id,
                'equipment_id' => $equipment->id,
                'kind' => $kind,
                'performed_on' => $performedOn->toDateString(),
                'hours' => $hours,
                'resets_service' => $resets,
                'performed_by' => $data['performed_by'] ?? null,
                'description' => $data['description'] ?? null,
                'labor_cost' => (string) $labor->toScale(2, RoundingMode::HalfUp),
                'parts_cost' => (string) $partsCost->toScale(2, RoundingMode::HalfUp),
                'total_cost' => (string) $labor->plus($partsCost)->toScale(2, RoundingMode::HalfUp),
                'currency' => $organization->currency ?? 'YER',
                'created_by' => auth()->id(),
            ]);
            foreach ($parts as $part) {
                $log->parts()->create($part);
            }

            $changes = [];
            if ($hours !== null && $hours > (float) $equipment->current_hours) {
                $changes['current_hours'] = $hours;
                EquipmentHourReading::query()->create([
                    'organization_id' => $equipment->organization_id, 'equipment_id' => $equipment->id,
                    'hours' => $hours, 'read_at' => $performedOn, 'created_by' => auth()->id(),
                ]);
            }
            if ($resets) {
                $changes['last_service_hours'] = $hours ?? ($changes['current_hours'] ?? (float) $equipment->current_hours);
                $changes['reminded_for_hours'] = null;
            }
            if ($changes) {
                $equipment->forceFill($changes)->save();
            }

            return $log;
        });
        $this->reminders->check($equipment->refresh());

        return $log;
    }

    /** Repairs, services and parts so far, plus the purchase price. */
    public function totalCost(Equipment $equipment): string
    {
        $maintenance = (string) (MaintenanceLog::query()->where('equipment_id', $equipment->id)->sum('total_cost') ?: '0');

        return (string) BigDecimal::of($maintenance)->plus(BigDecimal::of((string) ($equipment->purchase_cost ?? '0')))->toScale(2, RoundingMode::HalfUp);
    }

    private function warehouse(Equipment $equipment, ?string $id, string $field): Warehouse
    {
        $query = Warehouse::query()->where('organization_id', $equipment->organization_id);
        if ($equipment->farm_id) {
            $query->forFarm($equipment->farm_id);
        }

        return $query->find($id) ?? throw ValidationException::withMessages([$field => __('messages.warehouse_not_available')]);
    }

    private function hours(mixed $value, string $field): float
    {
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 1_000_000) {
            throw ValidationException::withMessages([$field => __('messages.equipment_hours_invalid')]);
        }

        return round((float) $value, 1);
    }

    private function format(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
    }
}
