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
        'supervisor' => 'مشرف',
        'worker' => 'عامل',
        'viewer' => 'مُطّلع',
    ],
    // Nested because permission names contain a dot (e.g. farms.view).
    'permission' => [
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
];
