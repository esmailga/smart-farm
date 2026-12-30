<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->boolean('map_locked')->default(false)->after('elevation_m');
            $table->unsignedSmallInteger('map_zoom')->nullable()->after('map_locked');
        });
    }

    public function down(): void
    {
        Schema::table('farms', function (Blueprint $table) {
            $table->dropColumn(['map_locked', 'map_zoom']);
        });
    }
};
