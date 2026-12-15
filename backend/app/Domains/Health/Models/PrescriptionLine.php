<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\DoseUnit;
use App\Domains\Health\Enums\TreatmentMethod;
use App\Domains\Inventory\Models\InventoryItem;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product (from the organization's stock) or practice of a prescription, with its
 * dose. PHI and REI are copied from the product when the prescription is signed.
 *
 * @property string $id
 * @property string $prescription_id
 * @property string|null $item_id
 * @property string $name
 * @property string|null $active_ingredient
 * @property string|null $dose
 * @property DoseUnit|null $dose_unit
 * @property TreatmentMethod|null $method
 * @property int|null $phi_days
 * @property int|null $rei_hours
 * @property string|null $notes
 * @property int $sort
 */
class PrescriptionLine extends Model
{
    use HasUuids;

    protected $fillable = [
        'prescription_id', 'item_id', 'name', 'active_ingredient', 'dose', 'dose_unit', 'method', 'phi_days', 'rei_hours', 'notes', 'sort',
    ];

    protected function casts(): array
    {
        return [
            'dose' => 'decimal:4',
            'dose_unit' => DoseUnit::class,
            'method' => TreatmentMethod::class,
            'phi_days' => 'integer',
            'rei_hours' => 'integer',
            'sort' => 'integer',
        ];
    }

    public function doseLabel(): ?string
    {
        if ($this->dose === null) {
            return null;
        }
        $dose = rtrim(rtrim((string) $this->dose, '0'), '.');

        return trim($dose.' '.($this->dose_unit?->getLabel() ?? ''));
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id')->withoutGlobalScopes();
    }
}
