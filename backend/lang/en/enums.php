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
        'supervisor' => 'Supervisor',
        'worker' => 'Worker',
        'viewer' => 'Viewer',
    ],
    // Nested because permission names contain a dot (e.g. farms.view).
    'permission' => [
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
];
