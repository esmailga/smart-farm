<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a fertilizer contains besides N, P and K, so soil and leaf tests can be matched to it. */
return new class extends Migration
{
    private const COLUMNS = ['ca_pct', 'mg_pct', 's_pct', 'fe_pct', 'zn_pct', 'mn_pct', 'cu_pct', 'b_pct'];

    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            foreach (self::COLUMNS as $column) {
                // Three decimals: trace elements are often a few hundredths of a percent.
                $table->decimal($column, 6, 3)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
