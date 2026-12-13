<?php

namespace App\Domains\Billing\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Package extends Plan
{
    protected $table = 'packages';

    /** @return BelongsToMany<Feature, $this> */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'package_features')
            ->using(PlanFeature::class)
            ->withPivot(['id', 'enabled', 'limit_value'])
            ->withTimestamps();
    }

    /** @return HasMany<PackageFeature, $this> */
    public function featureValues(): HasMany
    {
        return $this->hasMany(PackageFeature::class);
    }
}
