<?php

namespace App\Domains\Analytics\Models;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A report someone put together for a farm, emailed on a schedule when one is set.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $farm_id
 * @property string $name
 * @property string $group_by
 * @property list<string> $measures
 * @property array{crop_id?: string|null, period_id?: string|null} $filters
 * @property string|null $schedule
 * @property list<string> $recipients
 * @property Carbon|null $last_sent_at
 * @property string|null $created_by
 */
class AnalyticsReport extends Model
{
    use BelongsToOrganization, HasUuids, LogsAllActivity;

    protected $fillable = ['organization_id', 'farm_id', 'name', 'group_by', 'measures', 'filters', 'schedule', 'recipients', 'last_sent_at', 'created_by'];

    protected $attributes = ['filters' => '{}', 'recipients' => '[]'];

    protected function casts(): array
    {
        return ['measures' => 'array', 'filters' => 'array', 'recipients' => 'array', 'last_sent_at' => 'datetime'];
    }

    /** @return BelongsTo<Farm, $this> */
    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }
}
