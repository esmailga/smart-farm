<?php

namespace Database\Seeders;

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Seeder;

class AccessSeeder extends Seeder
{
    public function run(AccessManager $access): void
    {
        $access->syncDefinitions();
    }
}
