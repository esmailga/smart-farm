<?php

return [
    'greeting' => 'Hello :name,',
    'service_due' => [
        'title' => 'Service due soon: :name',
        'title_overdue' => 'Service due: :name',
        'body' => ':place. The hour meter is at :hours hours and the service is due at :due hours.',
        'open' => 'Open equipment',
    ],
    'stage_off' => [
        'title_ahead' => ':crop is :days days ahead of the calendar',
        'title_behind' => ':crop is :days days behind the calendar',
        'body' => ':stage was recorded on :date at :place. The calendar expects it from :from to :to.',
        'open' => 'Open the map',
        'plants' => '{1} :count plant|[2,*] :count plants',
    ],
    'task_assigned' => [
        'title' => 'New task: :title',
        'due' => 'Due :date',
        'open' => 'Open map',
    ],
    'case_reported' => [
        'title' => 'Plant problem :number reported on :farm',
        'body' => 'Severity: :severity.',
        'open' => 'Open case',
    ],
    'case_assigned' => [
        'title' => 'Case :number on :farm is yours',
        'body' => 'Severity: :severity.',
        'open' => 'Open case',
    ],
    'list_separator' => ', ',
    'weather_alert' => [
        'title' => 'Weather alert for :farm: :kinds',
        'open' => 'Open weather',
        'frost' => 'Frost on :date (:from–:to): down to :value °C (limit :limit °C).',
        'heat' => 'Heat on :date (:from–:to): up to :value °C (limit :limit °C).',
        'wind' => 'Strong wind on :date (:from–:to): gusts of :value km/h (limit :limit km/h).',
        'heavy_rain' => 'Heavy rain on :date: :value mm (limit :limit mm).',
        'disease_risk' => 'Fungal disease risk from :date :from: :value wet hours in a row (limit :limit).',
        'for_crop' => ':crop: :text',
    ],
    'imagery_alert' => [
        'title' => 'Crop vigour fell in :count area(s) of :farm',
        'line' => ':area: :index :value on :date, :drop% below its recent average of :baseline.',
        'open' => 'Open satellite imagery',
        'open_case' => 'Open a health case',
    ],
    'blueprint_changed' => [
        'title' => 'Change to :kind: :name',
        'body' => ':place. Lines to decide: :count. Your version stays as it is until you take or leave each line.',
        'open' => 'Review changes',
    ],
    'lab_test' => [
        'requested' => 'Test requested (:kind): :place',
        'sampled' => 'Sample taken (:kind): :place',
        'results' => 'Test results are in (:kind): :place',
        'advice' => 'Test advice is ready (:kind): :place',
        'farm' => 'Farm: :farm',
        'assign' => 'Farm: :farm. Nobody is assigned to take the sample yet.',
        'open' => 'Open test',
    ],
];
