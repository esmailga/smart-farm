<?php

namespace App\Domains\Tenancy\Exceptions;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class MissingOrganizationException extends LogicException
{
    public static function for(Model $model): self
    {
        return new self(sprintf('Cannot create [%s] without an organization.', $model::class));
    }

    public static function cannotMove(Model $model): self
    {
        return new self(sprintf('Cannot move [%s] to another organization.', $model::class));
    }
}
