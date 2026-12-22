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
    'list_separator' => '، ',
    'weather_alert' => [
        'title' => 'تنبيه طقس لمزرعة :farm: :kinds',
        'open' => 'افتح الطقس',
        'frost' => 'صقيع يوم :date (:from–:to): حتى :value °م (الحد :limit °م).',
        'heat' => 'حرارة شديدة يوم :date (:from–:to): حتى :value °م (الحد :limit °م).',
        'wind' => 'رياح قوية يوم :date (:from–:to): هبّات :value كم/س (الحد :limit كم/س).',
        'heavy_rain' => 'مطر غزير يوم :date: :value مم (الحد :limit مم).',
        'disease_risk' => 'خطر أمراض فطرية من يوم :date الساعة :from: :value ساعة رطوبة متتالية (الحد :limit).',
        'for_crop' => 'محصول :crop: :text',
    ],
    'imagery_alert' => [
        'title' => 'انخفض نشاط النبات في :count منطقة من :farm',
        'line' => ':area: قيمة :index :value في :date، أقل بنسبة :drop% من متوسطها الأخير :baseline.',
        'open' => 'فتح صور الأقمار الصناعية',
        'open_case' => 'فتح حالة صحية',
    ],
    'blueprint_changed' => [
        'title' => 'تعديل على :kind: :name',
        'body' => ':place. بنود تنتظر قرارك: :count. تبقى نسختك كما هي حتى تأخذ كل بند أو تتركه.',
        'open' => 'مراجعة التعديلات',
    ],
    'professionals' => [
        'open' => 'فتح',
        'submitted' => ':organization طلبت :type',
        'replacement_requested' => ':organization طلبت استبدال :type لديها، :name',
        'release_requested' => ':organization طلبت إنهاء عمل :type لديها، :name',
        'assigned' => ':name أصبح :type لديكم في :farms',
        'assigned_to_you' => 'تم تقديمك إلى :organization بصفة :type في :farms',
        'declined' => 'ردّت المنصة على طلبكم لـ :type',
        'released' => ':name لم يعد يعمل لديكم بصفة :type',
        'released_you' => 'لم تعد تعمل لدى :organization في :farms',
        'withdrawn' => 'سحبت المنصة :name (:type). لم يعد لديه وصول إلى :organization.',
        'needs_add_on_doctor' => ':member يريد طلب طبيب زراعي، لكن لا توجد مزرعة لديها باقة أو إضافة تشمله',
        'needs_add_on_engineer' => ':member يريد طلب مهندس زراعي، لكن لا توجد مزرعة لديها باقة أو إضافة تشمله',
    ],
];
