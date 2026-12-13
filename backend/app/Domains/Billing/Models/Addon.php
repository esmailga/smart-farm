<?php

namespace App\Domains\Billing\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Addon extends Plan
{
    protected $table = 'addons';

    /** @return BelongsToMany<Feature, $this> */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'addon_features')
            ->using(PlanFeature::class)
            ->withPivot(['id', 'enabled', 'limit_value'])
            ->withTimestamps();
    }

    /** @return HasMany<AddonFeature, $this> */
    public function featureValues(): HasMany
    {
        return $this->hasMany(AddonFeature::class);
    }
}
