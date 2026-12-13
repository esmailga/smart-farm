<?php

namespace App\Domains\Billing\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Value of a feature inside a package or add-on.
 *
 * @property bool $enabled
 * @property int|null $limit_value null = unlimited
 */
class PlanFeature extends Pivot
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $casts = [
        'enabled' => 'boolean',
        'limit_value' => 'integer',
    ];
}
