<?php

return [
    'membership_type' => [
        'member' => 'موظف',
        'consultant' => 'مستشار',
    ],
    'membership_status' => [
        'invited' => 'مدعو',
        'active' => 'نشط',
        'suspended' => 'موقوف',
    ],
    'feature_type' => [
        'boolean' => 'تشغيل / إيقاف',
        'limit' => 'حد',
    ],
    'subscription_status' => [
        'pending' => 'بانتظار الموافقة على الدفع',
        'trial' => 'تجريبي',
        'active' => 'نشط',
        'grace' => 'فترة سماح',
        'expired' => 'منتهي',
        'cancelled' => 'ملغى',
    ],
    'billing_cycle' => [
        'monthly' => 'شهري',
        'yearly' => 'سنوي',
    ],
    'dimension' => [
        'mass' => 'الكتلة',
        'volume' => 'الحجم',
        'length' => 'الطول',
        'area' => 'المساحة',
        'temperature' => 'درجة الحرارة',
        'count' => 'العدد',
        'duration' => 'المدة',
    ],
    'role' => [
        'org_owner' => 'مالك المؤسسة',
        'farm_manager' => 'مدير المزرعة',
        'agri_doctor' => 'طبيب زراعي',
        'agri_engineer' => 'مهندس زراعي',
        'supervisor' => 'مشرف',
        'worker' => 'عامل',
        'viewer' => 'مُطّلع',
    ],
    // Nested because permission names contain a dot (e.g. farms.view).
    'permission' => [
        'knowledge_base' => [
            'manage' => 'إدارة دليل أمراض النبات',
        ],
        'symptom_checker' => [
            'use' => 'استخدام فاحص الأعراض',
        ],
        'fertilization' => [
            'manage' => 'كتابة وتعديل خطط التسميد',
            'approve' => 'اعتماد خطط التسميد',
            'apply' => 'تسجيل عمليات التسميد',
        ],
        'stages' => [
            'record' => 'تسجيل مراحل النمو والملاحظات والصور',
        ],
        'equipment' => [
            'view' => 'عرض المعدات',
            'manage' => 'إدارة المعدات',
            'log' => 'تسجيل ساعات التشغيل والصيانة',
        ],
        'inventory' => [
            'view' => 'عرض المخزون',
            'manage' => 'إدارة المخزون',
        ],
        'harvests' => [
            'record' => 'تسجيل الحصاد',
        ],
        'catalogue' => [
            'manage' => 'إدارة دليل المحاصيل',
        ],
        'farms' => [
            'view' => 'عرض المزارع',
            'manage' => 'إدارة المزارع',
        ],
        'seasons' => [
            'manage' => 'إدارة المواسم',
        ],
        'members' => [
            'view' => 'عرض الأعضاء',
            'manage' => 'إدارة الأعضاء',
        ],
        'billing' => [
            'manage' => 'إدارة الفوترة',
        ],
        'reports' => [
            'view' => 'عرض التقارير',
            'export' => 'تصدير التقارير',
        ],
        'tasks' => [
            'manage' => 'إدارة المهام',
            'execute' => 'تنفيذ المهام',
        ],
        'health_cases' => [
            'view' => 'عرض الحالات الصحية',
            'manage' => 'إدارة الحالات الصحية',
        ],
        'prescriptions' => [
            'sign' => 'توقيع الوصفات',
        ],
        'activity' => [
            'view' => 'عرض سجل النشاط',
        ],
        'units' => [
            'manage' => 'تعديل أحجام الوحدات المحلية',
        ],
    ],
    'land_unit_type' => [
        'field' => 'حقل',
        'block' => 'قطعة',
        'section' => 'قسم',
        'greenhouse' => 'بيت محمي',
        'row' => 'صف',
        'bed' => 'مسكبة',
        'pond' => 'بركة',
        'building' => 'مبنى',
        'other' => 'أخرى',
    ],
    'plant_status' => [
        'healthy' => 'سليمة',
        'under_treatment' => 'تحت العلاج',
        'dead' => 'ميتة',
        'removed' => 'مُزالة',
        'replanted' => 'أُعيدت زراعتها',
    ],
    'crop_category' => [
        'fruit' => 'فاكهة',
        'vegetable' => 'خضروات',
        'cash_crop' => 'محصول نقدي',
        'field_crop' => 'محصول حقلي',
        'other' => 'أخرى',
    ],
    'crop_lifecycle' => [
        'perennial' => 'معمّر',
        'annual' => 'حولي',
    ],
    'harvest_part' => [
        'fruit' => 'الثمار',
        'leaf' => 'الأوراق',
        'tuber' => 'الدرنات',
        'bulb' => 'الأبصال',
        'other' => 'أخرى',
    ],
    'item_type' => [
        'fertilizer' => 'سماد',
        'pesticide' => 'مبيد',
        'seed_seedling' => 'بذور وشتلات',
        'packing_material' => 'مواد تعبئة',
        'fuel' => 'وقود',
        'tool' => 'أدوات وقطع غيار',
        'harvested_crop' => 'محصول محصود',
        'other' => 'أخرى',
    ],
    'movement_type' => [
        'purchase' => 'شراء / استلام',
        'harvest' => 'حصاد',
        'adjustment_in' => 'تسوية بالزيادة',
        'transfer_in' => 'نقل وارد',
        'usage' => 'استخدام في المزرعة',
        'sale' => 'بيع',
        'spoilage' => 'تلف / فقد',
        'adjustment_out' => 'تسوية بالنقص',
        'transfer_out' => 'نقل صادر',
    ],
    'equipment_status' => [
        'active' => 'قيد الاستخدام',
        'in_repair' => 'في الصيانة',
        'retired' => 'خارج الخدمة',
    ],
    'maintenance_kind' => [
        'service' => 'خدمة دورية',
        'repair' => 'إصلاح',
        'inspection' => 'فحص',
    ],
    'irrigation_asset_type' => [
        'well' => 'بئر',
        'pump' => 'مضخة',
        'tank' => 'خزان',
        'valve' => 'محبس',
        'pipe' => 'خط أنابيب',
    ],
    'asset_condition' => [
        'working' => 'يعمل',
        'needs_repair' => 'يحتاج إصلاح',
        'out_of_service' => 'متوقف',
    ],
    'calendar_mode' => [
        'days' => 'أيام من تاريخ البداية',
        'months' => 'أشهر السنة',
    ],
    'calendar_reference' => [
        'planting' => 'تاريخ الزراعة',
        'season' => 'بداية الموسم',
    ],
    'application_method' => [
        'soil' => 'أرضي',
        'fertigation' => 'مع مياه الري',
        'foliar' => 'رش ورقي',
    ],
    'approval_state' => [
        'approved' => 'معتمدة',
        'changed' => 'عُدلت بعد الاعتماد',
        'not_approved' => 'غير معتمدة',
    ],
    'task_kind' => [
        'general' => 'عام',
        'fertilizer' => 'تسميد',
        'maintenance' => 'صيانة',
    ],
    'task_status' => [
        'open' => 'مفتوحة',
        'done' => 'منجزة',
        'cancelled' => 'ملغاة',
    ],
    'task_source' => [
        'manual' => 'مُسندة',
        'worker' => 'أنشأها العامل',
        'fertilization_plan' => 'خطة التسميد',
        'equipment_service' => 'صيانة المعدات',
    ],
    'affected_part' => [
        'leaf' => 'الأوراق',
        'shoot' => 'الأفرع الحديثة والبراعم',
        'flower' => 'الأزهار',
        'fruit' => 'الثمار',
        'stem' => 'السيقان والأغصان',
        'trunk' => 'الجذع',
        'root' => 'الجذور',
        'whole_plant' => 'النبات كاملًا',
    ],
    'condition_type' => [
        'fungal' => 'مرض فطري',
        'bacterial' => 'مرض بكتيري',
        'viral' => 'مرض فيروسي',
        'pest' => 'آفة حشرية أو حيوانية',
        'nutrient_deficiency' => 'نقص عنصر غذائي',
        'physiological' => 'اضطراب فسيولوجي',
        'weed' => 'حشائش ضارة',
    ],
    'treatment_kind' => [
        'chemical' => 'كيميائي',
        'biological' => 'حيوي',
        'cultural' => 'ممارسة زراعية',
    ],
    'treatment_method' => [
        'spray' => 'رش',
        'drench' => 'سقي للتربة',
        'injection' => 'حقن في الجذع',
        'fertigation' => 'مع مياه الري',
        'soil_application' => 'إضافة أرضية',
        'dusting' => 'تعفير',
        'trunk_paint' => 'دهان للجذع',
        'trap' => 'مصائد',
    ],
    'toxicity_class' => [
        'ia' => 'Ia: شديد الخطورة جدًا',
        'ib' => 'Ib: عالي الخطورة',
        'ii' => 'II: متوسط الخطورة',
        'iii' => 'III: قليل الخطورة',
        'u' => 'U: غير مرجح الخطورة',
    ],
    'dose_unit' => [
        'ml_per_l' => 'مل لكل لتر',
        'g_per_l' => 'غرام لكل لتر',
        'ml_per_plant' => 'مل لكل نبتة',
        'g_per_plant' => 'غرام لكل نبتة',
        'l_per_ha' => 'لتر لكل هكتار',
        'kg_per_ha' => 'كغ لكل هكتار',
        'pcs_per_ha' => 'قطعة لكل هكتار',
    ],
];
