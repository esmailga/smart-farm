<?php

namespace App\Domains\Billing\Models;

use App\Support\Concerns\LogsAllActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Value of one feature in a addon (edited as a repeater row in the admin panel).
 *
 * @property string $feature_id
 * @property bool $enabled
 * @property int|null $limit_value null = unlimited
 */
class AddonFeature extends Model
{
    use HasUuids, LogsAllActivity;

    protected $table = 'addon_features';

    protected $fillable = ['addon_id', 'feature_id', 'enabled', 'limit_value'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'limit_value' => 'integer'];
    }

    /** @return BelongsTo<Feature, $this> */
    public function feature(): BelongsTo
    {
        return $this->belongsTo(Feature::class);
    }
}
