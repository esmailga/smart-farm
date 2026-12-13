<?php

namespace App\Domains\Farms\Exceptions;

use Illuminate\Validation\ValidationException;

/** Thrown for hierarchy mistakes; rendered as a translated validation error. */
class InvalidLandUnitException extends ValidationException
{
    public static function otherFarm(string $field = 'land_unit_id'): self
    {
        return static::withMessages([$field => __('messages.land_unit_other_farm')]);
    }

    public static function cycle(): self
    {
        return static::withMessages(['parent_id' => __('messages.land_unit_cycle')]);
    }
}
