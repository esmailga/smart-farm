<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganization;
use App\Support\Concerns\HasSyncVersion;
use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A quality grade for harvested crops, named by the organization (e.g. "First grade", "Export").
 *
 * @property string $id
 * @property string $name
 * @property int $sort
 * @property bool $is_active
 */
class HarvestGrade extends Model
{
    use BelongsToOrganization, HasSyncVersion, HasUuids, LogsAllActivity, SoftDeletes;

    protected $fillable = ['organization_id', 'name', 'sort', 'is_active'];

    protected $attributes = ['is_active' => true, 'sort' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }
}
