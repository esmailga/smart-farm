<?php

namespace App\Domains\Tasks\Models;

use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One worker on a task. completed_at is set by the system when they mark their part done,
 * which keeps a record of who did which work and when.
 *
 * @property string $id
 * @property string $task_id
 * @property string $user_id
 * @property Carbon|null $completed_at
 * @property string|null $fertilizer_application_id
 */
class TaskAssignee extends Model
{
    use HasUuids;

    protected $fillable = ['task_id', 'user_id', 'completed_at', 'fertilizer_application_id'];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<FertilizerApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(FertilizerApplication::class, 'fertilizer_application_id')->withoutGlobalScopes();
    }
}
