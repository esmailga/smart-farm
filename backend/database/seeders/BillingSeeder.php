<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Models\Addon;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\Package;
use Illuminate\Database\Seeder;

/**
 * Feature catalogue plus a starting package and the add-ons.
 *
 * Feature codes and names are kept in sync on every run. Packages and add-ons are
 * only created if missing: after that, platform admins own their prices and limits.
 * Prices are seeded as 0 and must be set by the platform admin. All prices are in YER.
 */
class BillingSeeder extends Seeder
{
    /** @var array<string, array{0: string, 1: string}> code => [en, ar] */
    private const FEATURE_NAMES = [
        'reports.standard' => ['Standard reports', 'التقارير الأساسية'],
        'analytics.advanced' => ['Advanced analytics', 'التحليلات المتقدمة'],
        'analytics.fertilizer_effect' => ['Fertilizer effect on yield', 'أثر الأسمدة على الإنتاج'],
        'analytics.fertilizer_effect.max_products' => ['Fertilizer effect: fertilizers compared at a time', 'أثر الأسمدة: عدد الأسمدة في المقارنة الواحدة'],
        'analytics.fertilizer_effect.max_seasons' => ['Fertilizer effect: seasons of history', 'أثر الأسمدة: عدد المواسم السابقة'],
        'analytics.fertilizer_effect.plant_level' => ['Fertilizer effect: per tree / row detail', 'أثر الأسمدة: تفاصيل لكل شجرة / صف'],
        'analytics.disease_spread' => ['Disease spread', 'انتشار الأمراض'],
        'analytics.disease_spread.max_diseases' => ['Disease spread: diseases tracked', 'انتشار الأمراض: عدد الأمراض المتابَعة'],
        'limits.max_crops' => ['Crops', 'المحاصيل'],
        'limits.max_plants' => ['Plants', 'النباتات'],
        'limits.max_users' => ['Users', 'المستخدمون'],
        'limits.max_photo_storage_mb' => ['Photo storage (MB)', 'مساحة الصور (ميجابايت)'],
        'modules.agri_doctor' => ['Plant protection engineer', 'المهندس الوقائي'],
        'modules.agri_engineer' => ['Agricultural engineer', 'المهندس الزراعي'],
        'modules.fruit_tracking' => ['Fruit tracking', 'تتبع الثمار'],
        'modules.satellite_imagery' => ['Satellite imagery', 'صور الأقمار الصناعية'],
        'modules.api_access' => ['API access', 'الوصول عبر الواجهة البرمجية'],
        'modules.custom_roles' => ['Custom roles', 'أدوار مخصصة'],
    ];

    /**
     * Base package limits agreed in the plan (section 12.3). null = unlimited.
     *
     * @var array<string, array{0: bool, 1: int|null}>
     */
    private const BASIC = [
        'reports.standard' => [true, null],
        'analytics.fertilizer_effect' => [true, null],
        'analytics.fertilizer_effect.max_products' => [true, 3],
        'analytics.fertilizer_effect.max_seasons' => [true, 2],
        'analytics.fertilizer_effect.plant_level' => [false, null],
        'analytics.disease_spread' => [true, null],
        'analytics.disease_spread.max_diseases' => [true, 2],
        'limits.max_crops' => [true, 18],
        // Listed so the platform admin can set them on the package; empty = unlimited.
        'limits.max_plants' => [true, null],
        'limits.max_users' => [true, null],
        'limits.max_photo_storage_mb' => [true, null],
    ];

    /** @var array<string, array{0: bool, 1: int|null}> */
    private const ADVANCED_ANALYTICS = [
        'analytics.advanced' => [true, null],
        'analytics.fertilizer_effect' => [true, null],
        'analytics.fertilizer_effect.max_products' => [true, null],
        'analytics.fertilizer_effect.max_seasons' => [true, null],
        'analytics.fertilizer_effect.plant_level' => [true, null],
        'analytics.disease_spread' => [true, null],
        'analytics.disease_spread.max_diseases' => [true, null],
    ];

    /** @var array<string, array{0: bool, 1: int|null}> */
    private const FRUIT_TRACKING = [
        'modules.fruit_tracking' => [true, null],
    ];

    /** @var array<string, array{0: bool, 1: int|null}> */
    private const AGRI_DOCTOR = [
        'modules.agri_doctor' => [true, null],
    ];

    /** @var array<string, array{0: bool, 1: int|null}> */
    private const AGRI_ENGINEER = [
        'modules.agri_engineer' => [true, null],
    ];

    /** @var array<string, array{0: bool, 1: int|null}> */
    private const SATELLITE_IMAGERY = [
        'modules.satellite_imagery' => [true, null],
    ];

    public function run(): void
    {
        foreach (FeatureCode::cases() as $code) {
            [$en, $ar] = self::FEATURE_NAMES[$code->value];
            Feature::query()->updateOrCreate(
                ['code' => $code->value],
                ['type' => $code->type()->value, 'name_translations' => ['en' => $en, 'ar' => $ar]],
            );
        }

        $basic = Package::query()->firstOrCreate(['code' => 'basic'], [
            'name_translations' => ['en' => 'Basic', 'ar' => 'الأساسية'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 1,
        ]);
        if ($basic->wasRecentlyCreated) {
            $this->attach($basic, self::BASIC);
        } else {
            // Packages created before the plant, user and photo limits were listed get them (unlimited).
            $this->attachMissing($basic, ['limits.max_plants' => [true, null], 'limits.max_users' => [true, null], 'limits.max_photo_storage_mb' => [true, null]]);
        }

        $addon = Addon::query()->firstOrCreate(['code' => 'advanced_analytics'], [
            'name_translations' => ['en' => 'Advanced Analytics', 'ar' => 'التحليلات المتقدمة'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 1,
        ]);
        if ($addon->wasRecentlyCreated) {
            $this->attach($addon, self::ADVANCED_ANALYTICS);
        }

        $doctor = Addon::query()->firstOrCreate(['code' => 'agri_doctor'], [
            'name_translations' => ['en' => 'Plant Protection Engineer', 'ar' => 'المهندس الوقائي'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 2,
        ]);
        if ($doctor->wasRecentlyCreated) {
            $this->attach($doctor, self::AGRI_DOCTOR);
        }

        $fruit = Addon::query()->firstOrCreate(['code' => 'fruit_tracking'], [
            'name_translations' => ['en' => 'Fruit Tracking', 'ar' => 'تتبع الثمار'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 3,
        ]);
        if ($fruit->wasRecentlyCreated) {
            $this->attach($fruit, self::FRUIT_TRACKING);
        }

        $imagery = Addon::query()->firstOrCreate(['code' => 'satellite_imagery'], [
            'name_translations' => ['en' => 'Satellite Imagery', 'ar' => 'صور الأقمار الصناعية'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 4,
        ]);
        if ($imagery->wasRecentlyCreated) {
            $this->attach($imagery, self::SATELLITE_IMAGERY);
        }

        $engineer = Addon::query()->firstOrCreate(['code' => 'agri_engineer'], [
            'name_translations' => ['en' => 'Agricultural Engineer', 'ar' => 'المهندس الزراعي'],
            'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'YER', 'sort' => 5,
        ]);
        if ($engineer->wasRecentlyCreated) {
            $this->attach($engineer, self::AGRI_ENGINEER);
        }
    }

    /** @param array<string, array{0: bool, 1: int|null}> $values */
    private function attachMissing(Package|Addon $plan, array $values): void
    {
        $have = $plan->featureValues()->pluck('feature_id')->all();
        $features = Feature::query()->whereIn('code', array_keys($values))->pluck('id', 'code');
        $this->attach($plan, array_filter($values, fn (string $code) => ! in_array($features[$code] ?? null, $have, true), ARRAY_FILTER_USE_KEY));
    }

    /** @param array<string, array{0: bool, 1: int|null}> $values */
    private function attach(Package|Addon $plan, array $values): void
    {
        $features = Feature::query()->whereIn('code', array_keys($values))->pluck('id', 'code');

        foreach ($values as $code => [$enabled, $limit]) {
            $plan->featureValues()->create([
                'feature_id' => $features[$code],
                'enabled' => $enabled,
                'limit_value' => $limit,
            ]);
        }
    }
}
