<?php

namespace App\Domains\Reports\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $report_key
 * @property array<string, mixed> $parameters
 * @property string $status
 * @property array<string, mixed>|null $result
 */
class ReportRun extends Model
{
    use BelongsToOrganization, HasUuids;

    protected $fillable = [
        'organization_id', 'farm_id', 'user_id', 'report_key', 'parameters', 'parameters_hash',
        'locale', 'status', 'result', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'result' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
