<?php

use Database\Seeders\CropCalendarSeeder;
use Database\Seeders\PlanBlueprintSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fertilizer and watering plans for every crop, calendars for varieties that ripen at another
 * time, qat counted from its last cut and coffee ripening from October to December, for
 * existing installs. A calendar or plan an admin changed, added or removed is kept as it is.
 */
return new class extends Migration
{
    /** The qat and coffee calendars as they were first seeded. */
    private const BEFORE = [
        'qat' => ['0' => [0, 15], '1' => [10, 30], '3' => [20, 50], '4' => [45, 70], '6' => [60, 90], '9' => [300, 365]],
        'coffee' => ['0' => [0, 30], '1' => [20, 60], '3' => [40, 90], '5' => [60, 90], '6' => [80, 100], '7' => [95, 240], '8' => [220, 300], '9' => [300, 365]],
    ];

    public function up(): void
    {
        // A fresh install seeds everything after migrating.
        if (! DB::table('crops')->exists()) {
            return;
        }
        $calendars = app(CropCalendarSeeder::class);
        foreach (self::BEFORE as $crop => $stages) {
            $calendars->replaceUnchanged($crop, $stages);
        }
        $calendars->run();
        app(PlanBlueprintSeeder::class)->run();
    }

    public function down(): void {}
};
