<?php

namespace Tests\Feature\Reference;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\PackageFeature;
use App\Domains\Reference\Enums\Dimension;
use App\Domains\Reference\Models\Unit;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;
use Tests\TestCase;

class SeedersTest extends TestCase
{
    #[Test]
    public function seeding_twice_does_not_duplicate_anything(): void
    {
        $this->seedReferenceData();
        $counts = [Unit::count(), Feature::count(), PackageFeature::count(), RoleModel::count(), PermissionModel::count()];

        $this->seedReferenceData();

        $this->assertSame($counts, [Unit::count(), Feature::count(), PackageFeature::count(), RoleModel::count(), PermissionModel::count()]);
    }

    #[Test]
    public function every_feature_code_role_and_permission_is_seeded(): void
    {
        $this->seedReferenceData();

        $this->assertEqualsCanonicalizing(array_column(FeatureCode::cases(), 'value'), Feature::query()->pluck('code')->all());
        $this->assertEqualsCanonicalizing(array_column(Role::cases(), 'value'), RoleModel::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(array_column(Permission::cases(), 'value'), PermissionModel::query()->pluck('name')->all());
    }

    #[Test]
    public function every_dimension_has_exactly_one_base_unit(): void
    {
        $this->seedReferenceData();

        foreach (Dimension::cases() as $dimension) {
            $base = Unit::query()->where('dimension', $dimension->value)->where('is_base', true)->pluck('code')->all();
            $this->assertSame([$dimension->baseUnitCode()], $base, $dimension->value);
        }
    }

    #[Test]
    public function seeded_names_exist_in_both_languages(): void
    {
        $this->seedReferenceData();

        foreach ([...Unit::all(), ...Feature::all()] as $model) {
            $this->assertNotEmpty($model->getTranslation('name', 'ar', false), $model->code);
            $this->assertNotEmpty($model->getTranslation('name', 'en', false), $model->code);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $model->getTranslation('name', 'ar', false), $model->code);
        }
    }
}
