<?php

return [
    'greeting' => 'مرحبًا :name،',
    'service_due' => [
        'title' => 'موعد خدمة قريب: :name',
        'title_overdue' => 'حان موعد الخدمة: :name',
        'body' => ':place. العداد عند :hours ساعة وموعد الخدمة عند :due ساعة.',
        'open' => 'فتح المعدة',
    ],
    'stage_off' => [
        'title_ahead' => ':crop مبكر :days يوم عن التقويم',
        'title_behind' => ':crop متأخر :days يوم عن التقويم',
        'body' => 'سُجلت مرحلة :stage بتاريخ :date في :place. التقويم يتوقعها من :from إلى :to.',
        'open' => 'فتح الخريطة',
        'plants' => '{1} نبتة واحدة|[2,*] :count نبتة',
    ],
    'task_assigned' => [
        'title' => 'مهمة جديدة: :title',
        'due' => 'الموعد :date',
        'open' => 'فتح الخريطة',
    ],
    'case_reported' => [
        'title' => 'بلاغ مشكلة نبات :number في :farm',
        'body' => 'الشدة: :severity.',
        'open' => 'فتح الحالة',
    ],
    'case_assigned' => [
        'title' => 'أُسندت إليك الحالة :number في :farm',
        'body' => 'الشدة: :severity.',
        'open' => 'فتح الحالة',
    ],
];
