<?php

/*
 * Farm map settings. Basemaps are raster tile URLs, so any provider can be used
 * by changing .env. Default satellite: Esri World Imagery (chosen 2026-12-13);
 * Esri's terms expect an ArcGIS account for commercial use, so register one
 * before launch.
 */
return [
    'basemaps' => [
        'satellite' => [
            'tiles' => env('MAP_SATELLITE_TILES', 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'),
            'attribution' => env('MAP_SATELLITE_ATTRIBUTION', 'Esri, Maxar, Earthstar Geographics, and the GIS User Community'),
            'max_zoom' => (int) env('MAP_SATELLITE_MAX_ZOOM', 19),
        ],
        'streets' => [
            'tiles' => env('MAP_STREETS_TILES', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
            'attribution' => env('MAP_STREETS_ATTRIBUTION', '© OpenStreetMap contributors'),
            'max_zoom' => (int) env('MAP_STREETS_MAX_ZOOM', 19),
        ],
    ],

    'default_basemap' => env('MAP_DEFAULT_BASEMAP', 'satellite'),

    // Where an empty farm map opens: Yemen.
    'default_center' => [44.2, 15.35],
    'default_zoom' => 6,
];
