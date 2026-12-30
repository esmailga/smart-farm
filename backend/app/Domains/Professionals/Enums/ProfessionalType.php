<?php

namespace App\Domains\Professionals\Enums;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Billing\Enums\FeatureCode;
use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** The two kinds of professional the platform vets and provides to organizations. */
enum ProfessionalType: string implements HasLabel
{
    use TranslatableEnum;

    case Doctor = 'agri_doctor';
    case Engineer = 'agri_engineer';

    public static function translationKey(): string
    {
        return 'enums.professional_type';
    }

    public function role(): Role
    {
        return Role::from($this->value);
    }

    /** The add-on a farm needs before this kind of professional can be requested for it. */
    public function addOn(): FeatureCode
    {
        return match ($this) {
            self::Doctor => FeatureCode::AgriDoctor,
            self::Engineer => FeatureCode::AgriEngineer,
        };
    }

    /** Who may press the matching "Request" button. */
    public function requestPermission(): Permission
    {
        return match ($this) {
            self::Doctor => Permission::RequestDoctor,
            self::Engineer => Permission::RequestEngineer,
        };
    }

    /** Who may press the matching "Request on-site visit" button. */
    public function visitRequestPermission(): Permission
    {
        return match ($this) {
            self::Doctor => Permission::RequestDoctorVisit,
            self::Engineer => Permission::RequestEngineerVisit,
        };
    }

    public static function forRole(?Role $role): ?self
    {
        return $role ? self::tryFrom($role->value) : null;
    }
}
