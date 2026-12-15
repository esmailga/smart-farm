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
];
