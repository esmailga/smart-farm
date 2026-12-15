<?php

namespace App\Domains\Health\Policies;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;

/**
 * Health cases, always within the farms a person can open:
 * - report: everyone in the field (workers, supervisors, engineers, doctors, managers);
 * - view: those who see health cases (not workers, who see only their own reports);
 * - update (assign a doctor, priority, close or reopen): farm managers and doctors;
 * - examine (examinations, diagnoses, lab samples): doctors, and only on farms whose
 *   package or add-ons include the Agricultural doctor module.
 */
class HealthCasePolicy
{
    public function __construct(
        private readonly AccessManager $access,
        private readonly Entitlements $entitlements,
    ) {}

    public function before(User $user, string $ability): ?bool
    {
        // Platform admins can look, but the doctor module still needs to be on.
        return $user->is_platform_admin && ! in_array($ability, ['examine', 'prescribe', 'apply'], true) ? true : null;
    }

    public function viewAny(User $user): bool
    {
        $organization = tenant();

        return $organization instanceof Organization
            && ($this->access->can($user, $organization, Permission::HealthCasesView)
                || $this->access->can($user, $organization, Permission::HealthCasesReport));
    }

    public function report(User $user, Farm $farm): bool
    {
        return $this->farmAllows($user, $farm, Permission::HealthCasesReport);
    }

    /** See every case of the farm (not only one's own reports). */
    public function viewAll(User $user, Farm $farm): bool
    {
        return $this->farmAllows($user, $farm, Permission::HealthCasesView);
    }

    public function view(User $user, HealthCase $case): bool
    {
        $farm = $this->farmOf($case);

        return $farm !== null && ($this->viewAll($user, $farm)
            || ($case->opened_by === $user->id && $this->access->canAccessFarm($user, $farm)));
    }

    public function update(User $user, HealthCase $case): bool
    {
        $farm = $this->farmOf($case);

        return $farm !== null && $this->access->canAccessFarm($user, $farm)
            && ($this->can($user, $farm, Permission::HealthCasesManage) || $this->can($user, $farm, Permission::FarmsManage));
    }

    public function examine(User $user, HealthCase $case): bool
    {
        $farm = $this->farmOf($case);

        return $farm !== null && $case->status->isActive()
            && $this->farmAllows($user, $farm, Permission::HealthCasesManage)
            && $this->entitlements->enabled($farm, FeatureCode::AgriDoctor);
    }

    /** Write and sign prescriptions: a doctor's work, so the module must be on. */
    public function prescribe(User $user, HealthCase $case): bool
    {
        return $this->examine($user, $case) && $this->can($user, $this->farmOf($case), Permission::PrescriptionsSign);
    }

    /** Record that a prescribed treatment was applied (from its task). */
    public function apply(User $user, HealthCase $case): bool
    {
        $farm = $this->farmOf($case);

        return $farm !== null && $case->status->isActive() && $this->access->canAccessFarm($user, $farm)
            && ($this->can($user, $farm, Permission::FertilizationApply) || $this->can($user, $farm, Permission::HealthCasesManage));
    }

    public function delete(User $user, HealthCase $case): bool
    {
        $farm = $this->farmOf($case);

        return $farm !== null && $this->farmAllows($user, $farm, Permission::FarmsManage);
    }

    private function farmAllows(User $user, Farm $farm, Permission $permission): bool
    {
        return $this->can($user, $farm, $permission) && $this->access->canAccessFarm($user, $farm);
    }

    private function can(User $user, Farm $farm, Permission $permission): bool
    {
        $organization = Organization::query()->find($farm->organization_id);

        return $organization !== null && $this->access->can($user, $organization, $permission);
    }

    private function farmOf(HealthCase $case): ?Farm
    {
        return Farm::query()->withoutGlobalScopes()->find($case->farm_id);
    }
}
