<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opening the organization panel became a permission. Everyone could open it before, so
 * doctors and engineers provided by the platform get it in their limit too.
 */
return new class extends Migration
{
    private const PERMISSION = 'organization_panel.open';

    public function up(): void
    {
        app(AccessManager::class)->syncDefinitions();
        $this->changeLimits(fn (array $limit) => array_values(array_unique([...$limit, self::PERMISSION])));
    }

    public function down(): void
    {
        $this->changeLimits(fn (array $limit) => array_values(array_diff($limit, [self::PERMISSION])));
    }

    private function changeLimits(callable $change): void
    {
        foreach (DB::table('vetted_professionals')->pluck('permissions', 'id') as $id => $limit) {
            DB::table('vetted_professionals')->where('id', $id)->update(['permissions' => json_encode($change(json_decode($limit, true) ?? []))]);
        }
    }
};
