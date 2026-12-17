<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\InvoiceLineType;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an invoice. The description is kept in both languages at the time
 * the invoice is issued, so renaming a package later does not change old invoices.
 *
 * @property string $id
 * @property string $invoice_id
 * @property InvoiceLineType $type
 * @property array<string, string> $description
 * @property int|null $days
 * @property string $amount
 */
class InvoiceLine extends Model
{
    use HasUuids;

    protected $fillable = ['invoice_id', 'type', 'package_id', 'addon_id', 'description', 'days', 'amount', 'sort'];

    protected function casts(): array
    {
        return [
            'type' => InvoiceLineType::class,
            'description' => 'array',
            'days' => 'integer',
            'amount' => 'decimal:2',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function label(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $this->description[$locale] ?? $this->description['ar'] ?? $this->description['en'] ?? '';
    }
}
