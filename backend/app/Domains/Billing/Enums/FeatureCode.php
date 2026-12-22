<?php

namespace App\Domains\Billing\Enums;

/**
 * Every gated capability in the product. The values are stored in `features.code`.
 * Limits are per farm. A limit of null means unlimited.
 */
enum FeatureCode: string
{
    // Reports & analytics
    case ReportsStandard = 'reports.standard';
    case AnalyticsAdvanced = 'analytics.advanced';
    case FertilizerEffect = 'analytics.fertilizer_effect';
    case FertilizerEffectMaxProducts = 'analytics.fertilizer_effect.max_products';
    case FertilizerEffectMaxSeasons = 'analytics.fertilizer_effect.max_seasons';
    case FertilizerEffectPlantLevel = 'analytics.fertilizer_effect.plant_level';
    case DiseaseSpread = 'analytics.disease_spread';
    case DiseaseSpreadMaxDiseases = 'analytics.disease_spread.max_diseases';

    // Catalogue & usage limits
    case MaxCrops = 'limits.max_crops';
    case MaxPlants = 'limits.max_plants';
    case MaxUsers = 'limits.max_users';
    /** Megabytes of photos kept for one farm. */
    case MaxPhotoStorage = 'limits.max_photo_storage_mb';

    // Modules
    case AgriDoctor = 'modules.agri_doctor';
    case AgriEngineer = 'modules.agri_engineer';
    case FruitTracking = 'modules.fruit_tracking';
    case SatelliteImagery = 'modules.satellite_imagery';
    case ApiAccess = 'modules.api_access';
    case CustomRoles = 'modules.custom_roles';

    public function type(): FeatureType
    {
        return match ($this) {
            self::FertilizerEffectMaxProducts,
            self::FertilizerEffectMaxSeasons,
            self::DiseaseSpreadMaxDiseases,
            self::MaxCrops,
            self::MaxPlants,
            self::MaxUsers,
            self::MaxPhotoStorage => FeatureType::Limit,
            default => FeatureType::Boolean,
        };
    }
}
