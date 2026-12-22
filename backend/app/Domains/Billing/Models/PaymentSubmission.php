<?php

namespace App\Domains\Billing\Models;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentStatus;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Models\User;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A payment the owner made outside the system (bank, exchange office, cash) and
 * recorded against an invoice, waiting for a platform admin to approve or reject it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $invoice_id
 * @property string|null $submitted_by_id
 * @property string $amount
 * @property string $currency
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property Carbon $paid_on
 * @property string|null $receipt_path
 * @property string|null $receipt_original_hash
 * @property string|null $receipt_hash
 * @property bool $receipt_duplicate the same picture was sent for another invoice
 * @property string|null $notes
 * @property PaymentStatus $status
 * @property string|null $approved_amount
 * @property string|null $reviewed_by_id
 * @property Carbon|null $reviewed_at
 * @property string|null $rejection_reason
 */
class PaymentSubmission extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = [
        'organization_id', 'invoice_id', 'submitted_by_id', 'amount', 'currency', 'method', 'reference', 'paid_on',
        'receipt_path', 'receipt_original_hash', 'receipt_hash', 'receipt_duplicate', 'notes', 'status', 'approved_amount', 'reviewed_by_id', 'reviewed_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'paid_on' => 'date',
            'receipt_duplicate' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }
}
