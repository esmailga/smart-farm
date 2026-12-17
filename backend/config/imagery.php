<?php

/*
| Satellite imagery (Phase 5). Free Sentinel-2 images are processed by the Python
| worker in imagery-worker/ and the results are stored per farm. Only farms with
| the Satellite Imagery add-on (modules.satellite_imagery) are processed.
*/

$ramp = [[-0.2, '#a50026'], [0.1, '#d73027'], [0.2, '#fdae61'], [0.35, '#fee08b'], [0.5, '#a6d96a'], [0.7, '#1a9850'], [0.9, '#006837']];

return [
    'worker_url' => env('IMAGERY_WORKER_URL', 'http://imagery-worker:8001'),
    'timeout' => (int) env('IMAGERY_WORKER_TIMEOUT', 600),

    // Overlay PNGs. Private: they are served through an authorized route.
    'disk' => env('IMAGERY_DISK', 'local'),

    // Area types that get index statistics (rows and single plants are smaller than a 10 m pixel).
    'area_types' => ['field', 'block', 'section', 'greenhouse'],

    'indices' => ['ndvi', 'ndre', 'ndwi', 'evi'],

    // [value, colour] stops for the map overlays and legends.
    'ramps' => [
        'ndvi' => $ramp,
        'evi' => $ramp,
        'ndre' => [[-0.1, '#a50026'], [0.1, '#fdae61'], [0.2, '#fee08b'], [0.35, '#a6d96a'], [0.5, '#1a9850'], [0.7, '#006837']],
        'ndwi' => [[-0.4, '#8c510a'], [-0.2, '#d8b365'], [0, '#f6e8c3'], [0.15, '#c7eae5'], [0.3, '#5ab4ac'], [0.5, '#01665e']],
    ],

    'max_scene_cloud' => 60,  // % of the whole tile; cloudier scenes are not even read
    'max_area_cloud' => 20,   // % of an area; cloudier areas are skipped for that scene
    'backfill_months' => 12,  // history fetched the first time a farm is processed
    'lookback_days' => 10,    // later runs look this far back (scenes can arrive a few days late)
    'scenes_per_call' => 20,

    // NDVI drop alert: the newest value against the average of earlier clear scenes.
    'alert' => [
        'index' => 'ndvi',
        'drop_pct' => 15,
        'baseline_days' => 60,
        'min_baseline_scenes' => 2,
        'min_baseline' => 0.2,   // bare ground and soil are not watched
        'recent_days' => 10,     // only alert on new scenes
    ],
];
