<?php

namespace App\Domains\Health\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A crop (root id) a condition affects. A condition with no crops applies to any crop.
 *
 * @property string $id
 * @property string $health_condition_id
 * @property string $crop_id
 */
class HealthConditionCrop extends Model
{
    use HasUuids;

    protected $fillable = ['health_condition_id', 'crop_id'];
}
