<?php

/*
| Satellite imagery (Phase 5). Free Sentinel-2 images are processed by the Python
| worker in imagery-worker/ and the results are stored per farm. Only farms with
| the Satellite Imagery add-on (modules.satellite_imagery) are processed.
*/

$ramp = [[-0.2, '#a50026'], [0.1, '#d73027'], [0.2, '#fdae61'], [0.35, '#fee08b'], [0.5, '#a6d96a'], [0.7, '#1a9850'], [0.9, '#006837']];

return [
    'worker_url' => env('IMAGERY_WORKER_URL', 'http://imagery-worker:8001'),
    // Seconds one call may take. A queued job makes calls for up to job_seconds, then continues in a new turn.
    'timeout' => (int) env('IMAGERY_WORKER_TIMEOUT', 240),
    'job_seconds' => 500,

    // Downloads have their own queue, with longer limits than other jobs (config/queue.php and config/horizon.php).
    'queue_connection' => env('IMAGERY_QUEUE_CONNECTION', 'redis-imagery'),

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
    'scenes_per_call' => 5,

    // Weak spots: patches inside an area that are well below the rest of that area in the same image.
    'weak_spots' => [
        // How far below the area's middle value a pixel must be. Patchy areas need more (see imagery-worker/worker/spots.py).
        'min_difference' => ['ndvi' => 0.10, 'ndre' => 0.05, 'ndwi' => 0.08, 'evi' => 0.08],
        'min_pixels' => 4,         // 400 m²; anything smaller is too little to trust
        'min_area_pixels' => 20,   // areas under about 2,000 m² have no reliable "rest of the area"
        'min_ndvi' => 0.2,         // mostly bare areas are not checked
        'history_days' => 60,      // earlier images a spot is compared with, and how far back stored images are checked
        'history_images' => 5,
    ],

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
