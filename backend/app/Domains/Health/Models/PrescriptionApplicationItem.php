<?php

namespace App\Domains\Health\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of one prescription line was used in an application, and its stock movement.
 *
 * @property string $id
 * @property string $prescription_application_id
 * @property string $prescription_line_id
 * @property string $quantity
 * @property string $unit
 * @property string|null $stock_movement_id
 */
class PrescriptionApplicationItem extends Model
{
    use HasUuids;

    protected $fillable = ['prescription_application_id', 'prescription_line_id', 'quantity', 'unit', 'stock_movement_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6'];
    }

    /** @return BelongsTo<PrescriptionLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PrescriptionLine::class, 'prescription_line_id');
    }
}
