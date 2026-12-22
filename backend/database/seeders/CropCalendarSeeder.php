<?php

namespace Database\Seeders;

use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\GrowthStage;
use Illuminate\Database\Seeder;

/**
 * Platform crop calendars for the launch crops, in days (the default), for review.
 *
 * Vegetables count from planting (sowing or transplanting). Trees, coffee and qat count
 * from the start of the farm's season, since they repeat their stages every year.
 * Values are typical for Yemen and vary with altitude; organizations and farm managers
 * adjust them, or switch a farm to months. Re-seeding never changes an existing calendar.
 */
class CropCalendarSeeder extends Seeder
{
    /** crop code => [BBCH stage => [start day, end day]] */
    private const CALENDARS = [
        'tomato' => ['0' => [0, 7], '1' => [7, 21], '2' => [21, 35], '5' => [30, 45], '6' => [40, 60], '7' => [50, 80], '8' => [75, 110], '9' => [110, 130]],
        'cucumber' => ['0' => [0, 7], '1' => [7, 18], '2' => [15, 25], '5' => [22, 32], '6' => [28, 45], '7' => [35, 55], '8' => [45, 70], '9' => [70, 90]],
        'sweet_pepper' => ['0' => [0, 10], '1' => [10, 25], '2' => [25, 40], '5' => [35, 50], '6' => [45, 70], '7' => [60, 95], '8' => [85, 120], '9' => [120, 150]],
        'zucchini' => ['0' => [0, 7], '1' => [7, 25], '5' => [25, 35], '6' => [32, 50], '7' => [36, 60], '8' => [45, 80], '9' => [80, 100]],
        'chili' => ['0' => [0, 10], '1' => [10, 25], '2' => [25, 45], '5' => [40, 55], '6' => [50, 80], '7' => [60, 110], '8' => [90, 150], '9' => [150, 180]],
        'eggplant' => ['0' => [0, 10], '1' => [10, 30], '2' => [25, 45], '5' => [40, 55], '6' => [50, 75], '7' => [60, 100], '8' => [75, 120], '9' => [120, 140]],
        'carrot' => ['0' => [0, 15], '1' => [15, 45], '4' => [45, 90], '9' => [90, 110]],
        'potato' => ['0' => [0, 20], '1' => [15, 30], '2' => [25, 40], '3' => [30, 50], '4' => [40, 80], '6' => [50, 70], '9' => [90, 120]],
        'onion' => ['0' => [0, 15], '1' => [15, 60], '4' => [60, 110], '9' => [110, 140]],
        'mango' => ['0' => [0, 20], '1' => [15, 45], '3' => [30, 75], '5' => [60, 90], '6' => [75, 110], '7' => [100, 200], '8' => [180, 240], '9' => [240, 365]],
        'orange' => ['0' => [0, 20], '1' => [15, 40], '3' => [30, 60], '5' => [40, 60], '6' => [50, 80], '7' => [75, 240], '8' => [220, 300], '9' => [300, 365]],
        'tangerine' => ['0' => [0, 20], '1' => [15, 40], '3' => [30, 60], '5' => [40, 60], '6' => [50, 80], '7' => [75, 220], '8' => [200, 280], '9' => [280, 365]],
        'grape' => ['0' => [0, 15], '1' => [10, 30], '3' => [20, 50], '5' => [35, 50], '6' => [45, 60], '7' => [55, 110], '8' => [100, 140], '9' => [150, 365]],
        'pomegranate' => ['0' => [0, 20], '1' => [15, 40], '3' => [30, 60], '5' => [40, 60], '6' => [50, 90], '7' => [80, 170], '8' => [160, 200], '9' => [220, 365]],
        'coffee' => ['0' => [0, 30], '1' => [20, 60], '3' => [40, 90], '5' => [60, 90], '6' => [80, 100], '7' => [95, 240], '8' => [220, 300], '9' => [300, 365]],
        'date_palm' => ['1' => [0, 60], '5' => [30, 60], '6' => [45, 75], '7' => [70, 150], '8' => [140, 200]],
        'banana' => ['0' => [0, 60], '1' => [30, 210], '5' => [210, 270], '7' => [250, 340], '8' => [330, 365], '9' => [355, 365]],
        'qat' => ['0' => [0, 15], '1' => [10, 30], '3' => [20, 50], '4' => [45, 70], '6' => [60, 90], '9' => [300, 365]],
    ];

    public function run(): void
    {
        foreach (self::CALENDARS as $code => $stages) {
            $crop = Crop::query()->withoutGlobalScopes()->whereNull('organization_id')->where('code', $code)->first();
            if (! $crop) {
                continue;
            }
            $exists = CropCalendar::query()->withoutGlobalScopes()->whereNull('organization_id')
                ->where('crop_id', $crop->id)->whereNull('crop_variety_id')->exists();
            if ($exists) {
                continue;
            }
            $calendar = CropCalendar::query()->create(['crop_id' => $crop->id, 'mode' => 'days']);
            $sort = 0;
            foreach ($stages as $bbch => [$start, $end]) {
                $stage = GrowthStage::query()->where('crop_id', $crop->id)->where('bbch_code', (string) $bbch)->first();
                if ($stage) {
                    $calendar->stages()->create(['growth_stage_id' => $stage->id, 'starts_at' => $start, 'ends_at' => $end, 'sort' => $sort++]);
                }
            }
        }
    }
}
