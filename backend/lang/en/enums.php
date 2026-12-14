<?php

return [
    'membership_type' => [
        'member' => 'Staff member',
        'consultant' => 'Consultant',
    ],
    'membership_status' => [
        'invited' => 'Invited',
        'active' => 'Active',
        'suspended' => 'Suspended',
    ],
    'feature_type' => [
        'boolean' => 'On / off',
        'limit' => 'Limit',
    ],
    'subscription_status' => [
        'pending' => 'Awaiting payment approval',
        'trial' => 'Trial',
        'active' => 'Active',
        'grace' => 'Grace period',
        'expired' => 'Expired',
        'cancelled' => 'Cancelled',
    ],
    'billing_cycle' => [
        'monthly' => 'Monthly',
        'yearly' => 'Yearly',
    ],
    'dimension' => [
        'mass' => 'Mass',
        'volume' => 'Volume',
        'length' => 'Length',
        'area' => 'Area',
        'temperature' => 'Temperature',
        'count' => 'Count',
        'duration' => 'Duration',
    ],
    'role' => [
        'org_owner' => 'Organization owner',
        'farm_manager' => 'Farm manager',
        'agri_doctor' => 'Agricultural doctor',
        'agri_engineer' => 'Agricultural engineer',
        'supervisor' => 'Supervisor',
        'worker' => 'Worker',
        'viewer' => 'Viewer',
    ],
    // Nested because permission names contain a dot (e.g. farms.view).
    'permission' => [
        'knowledge_base' => [
            'manage' => 'Manage the health knowledge base',
        ],
        'symptom_checker' => [
            'use' => 'Use the symptom checker',
        ],
        'fertilization' => [
            'manage' => 'Write and change fertilization plans',
            'approve' => 'Approve fertilization plans',
            'apply' => 'Record fertilizer applications',
        ],
        'stages' => [
            'record' => 'Record growth stages, notes and photos',
        ],
        'equipment' => [
            'view' => 'View equipment',
            'manage' => 'Manage equipment',
            'log' => 'Record equipment hours and maintenance',
        ],
        'inventory' => [
            'view' => 'View stock',
            'manage' => 'Manage stock',
        ],
        'harvests' => [
            'record' => 'Record harvests',
        ],
        'catalogue' => [
            'manage' => 'Manage crop catalogue',
        ],
        'farms' => [
            'view' => 'View farms',
            'manage' => 'Manage farms',
        ],
        'seasons' => [
            'manage' => 'Manage seasons',
        ],
        'members' => [
            'view' => 'View members',
            'manage' => 'Manage members',
        ],
        'billing' => [
            'manage' => 'Manage billing',
        ],
        'reports' => [
            'view' => 'View reports',
            'export' => 'Export reports',
        ],
        'tasks' => [
            'manage' => 'Manage tasks',
            'execute' => 'Carry out tasks',
        ],
        'health_cases' => [
            'view' => 'View health cases',
            'manage' => 'Manage health cases',
        ],
        'prescriptions' => [
            'sign' => 'Sign prescriptions',
        ],
        'activity' => [
            'view' => 'View activity log',
        ],
        'units' => [
            'manage' => 'Change local unit sizes',
        ],
    ],
    'land_unit_type' => [
        'field' => 'Field',
        'block' => 'Block',
        'section' => 'Section',
        'greenhouse' => 'Greenhouse',
        'row' => 'Row',
        'bed' => 'Bed',
        'pond' => 'Pond',
        'building' => 'Building',
        'other' => 'Other',
    ],
    'plant_status' => [
        'healthy' => 'Healthy',
        'under_treatment' => 'Under treatment',
        'dead' => 'Dead',
        'removed' => 'Removed',
        'replanted' => 'Replanted',
    ],
    'crop_category' => [
        'fruit' => 'Fruit',
        'vegetable' => 'Vegetable',
        'cash_crop' => 'Cash crop',
        'field_crop' => 'Field crop',
        'other' => 'Other',
    ],
    'crop_lifecycle' => [
        'perennial' => 'Perennial',
        'annual' => 'Annual',
    ],
    'harvest_part' => [
        'fruit' => 'Fruit',
        'leaf' => 'Leaves',
        'tuber' => 'Tubers',
        'bulb' => 'Bulbs',
        'other' => 'Other',
    ],
    'item_type' => [
        'fertilizer' => 'Fertilizer',
        'pesticide' => 'Pesticide',
        'seed_seedling' => 'Seeds and seedlings',
        'packing_material' => 'Packing material',
        'fuel' => 'Fuel',
        'tool' => 'Tools and spare parts',
        'harvested_crop' => 'Harvested crop',
        'other' => 'Other',
    ],
    'movement_type' => [
        'purchase' => 'Purchase / receipt',
        'harvest' => 'Harvest',
        'adjustment_in' => 'Stock count increase',
        'transfer_in' => 'Transfer in',
        'usage' => 'Used on the farm',
        'sale' => 'Sale',
        'spoilage' => 'Spoilage / loss',
        'adjustment_out' => 'Stock count decrease',
        'transfer_out' => 'Transfer out',
    ],
    'equipment_status' => [
        'active' => 'In use',
        'in_repair' => 'In repair',
        'retired' => 'Retired',
    ],
    'maintenance_kind' => [
        'service' => 'Regular service',
        'repair' => 'Repair',
        'inspection' => 'Inspection',
    ],
    'irrigation_asset_type' => [
        'well' => 'Well',
        'pump' => 'Pump',
        'tank' => 'Tank',
        'valve' => 'Valve',
        'pipe' => 'Pipe line',
    ],
    'asset_condition' => [
        'working' => 'Working',
        'needs_repair' => 'Needs repair',
        'out_of_service' => 'Out of service',
    ],
    'calendar_mode' => [
        'days' => 'Days from a start date',
        'months' => 'Months of the year',
    ],
    'calendar_reference' => [
        'planting' => 'Planting date',
        'season' => 'Season start',
    ],
    'application_method' => [
        'soil' => 'Soil',
        'fertigation' => 'Fertigation (with irrigation)',
        'foliar' => 'Foliar spray',
    ],
    'approval_state' => [
        'approved' => 'Approved',
        'changed' => 'Changed after approval',
        'not_approved' => 'Not approved',
    ],
    'task_kind' => [
        'general' => 'General',
        'fertilizer' => 'Fertilizer',
        'maintenance' => 'Maintenance',
    ],
    'task_status' => [
        'open' => 'Open',
        'done' => 'Done',
        'cancelled' => 'Cancelled',
    ],
    'task_source' => [
        'manual' => 'Assigned',
        'worker' => 'Created by the worker',
        'fertilization_plan' => 'Fertilization plan',
        'equipment_service' => 'Equipment service',
    ],
    'affected_part' => [
        'leaf' => 'Leaves',
        'shoot' => 'Shoots and buds',
        'flower' => 'Flowers',
        'fruit' => 'Fruit',
        'stem' => 'Stems and branches',
        'trunk' => 'Trunk',
        'root' => 'Roots',
        'whole_plant' => 'Whole plant',
    ],
    'condition_type' => [
        'fungal' => 'Fungal disease',
        'bacterial' => 'Bacterial disease',
        'viral' => 'Viral disease',
        'pest' => 'Pest',
        'nutrient_deficiency' => 'Nutrient deficiency',
        'physiological' => 'Physiological disorder',
        'weed' => 'Weed',
    ],
    'treatment_kind' => [
        'chemical' => 'Chemical',
        'biological' => 'Biological',
        'cultural' => 'Farming practice',
    ],
    'treatment_method' => [
        'spray' => 'Spray',
        'drench' => 'Soil drench',
        'injection' => 'Trunk injection',
        'fertigation' => 'With irrigation water',
        'soil_application' => 'Soil application',
        'dusting' => 'Dusting',
        'trunk_paint' => 'Trunk paint',
        'trap' => 'Traps',
    ],
    'toxicity_class' => [
        'ia' => 'Ia: extremely hazardous',
        'ib' => 'Ib: highly hazardous',
        'ii' => 'II: moderately hazardous',
        'iii' => 'III: slightly hazardous',
        'u' => 'U: unlikely to be hazardous',
    ],
    'dose_unit' => [
        'ml_per_l' => 'ml per litre',
        'g_per_l' => 'g per litre',
        'ml_per_plant' => 'ml per plant',
        'g_per_plant' => 'g per plant',
        'l_per_ha' => 'litres per hectare',
        'kg_per_ha' => 'kg per hectare',
        'pcs_per_ha' => 'pieces per hectare',
    ],
];
