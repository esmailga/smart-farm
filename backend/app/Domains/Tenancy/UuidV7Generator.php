<?php

namespace App\Domains\Tenancy;

use Illuminate\Support\Str;
use Stancl\Tenancy\Contracts\UniqueIdentifierGenerator;

class UuidV7Generator implements UniqueIdentifierGenerator
{
    public static function generate($resource): string
    {
        return (string) Str::uuid7();
    }
}
