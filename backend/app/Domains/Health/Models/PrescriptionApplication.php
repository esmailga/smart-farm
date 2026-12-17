<?php

namespace App\Domains\Health\Models;

use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tasks\Models\Task;
use App\Models\User;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One planned application of a signed prescription, done through its task. When it is
 * recorded the products used come out of stock and the safety intervals start.
 *
 * @property string $id
 * @property string $prescription_id
 * @property int $sequence
 * @property Carbon $due_on
 * @property ApplicationStatus $status
 * @property string|null $task_id
 * @property Carbon|null $applied_at
 * @property string|null $warehouse_id
 * @property string|null $recorded_by
 * @property string|null $notes
 */
class PrescriptionApplication extends Model
{
    use HasSyncVersion, HasUuids, LogsAllActivity;

    protected $fillable = ['prescription_id', 'sequence', 'due_on', 'status', 'task_id', 'applied_at', 'warehouse_id', 'recorded_by', 'notes', 'weather'];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'due_on' => 'date',
            'status' => ApplicationStatus::class,
            'applied_at' => 'datetime',
            'weather' => 'array',
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withoutGlobalScopes();
    }

    /** @return HasMany<PrescriptionApplicationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionApplicationItem::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class)->withoutGlobalScopes();
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
