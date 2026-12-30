<?php

namespace App\Filament\Org\Resources\MembershipResource\Pages;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\MembershipResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class EditMembership extends EditRecord
{
    protected static string $resource = MembershipResource::class;

    /** @var array{role?: string|null, farm_ids?: list<string>} */
    private array $access = [];

    /** @var array<string, array{allowed: bool, scope: PermissionScope|string|null}> */
    private array $permissions = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Membership $membership */
        $membership = $this->getRecord();
        $members = app(Members::class);

        return [
            ...$data,
            'role' => $members->role($membership)?->value,
            'farm_ids' => $members->farmIds($membership),
            'permissions' => $this->permissionState($membership),
        ];
    }

    /**
     * Each permission as the member has it now: the role's, with the owner's changes applied.
     *
     * @return array<string, array{allowed: bool, scope: string}>
     */
    private function permissionState(Membership $membership): array
    {
        $members = app(Members::class);
        $role = $members->role($membership);
        $changes = $members->permissionChanges($membership);
        $state = [];
        foreach (Permission::cases() as $permission) {
            if ($permission->isOwnerOnly()) {
                continue;
            }
            $change = $changes[$permission->value] ?? null;
            $state[MembershipResource::permissionKey($permission)] = [
                'allowed' => ! ($role === Role::Worker && $permission === Permission::OrganizationPanelOpen)
                    && $members->platformAllows($membership, $permission)
                    && ($change ? $change->effect === PermissionEffect::Added : $members->roleHas($membership, $permission)),
                'scope' => ($change?->scope ?? PermissionScope::AssignedFarms)->value,
            ];
        }

        return $state;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->access = ['role' => $data['role'] ?? null, 'farm_ids' => array_values($data['farm_ids'] ?? [])];
        $this->permissions = [];
        foreach (Permission::cases() as $permission) {
            $choice = $data['permissions'][MembershipResource::permissionKey($permission)] ?? null;
            if (is_array($choice)) {
                $this->permissions[$permission->value] = ['allowed' => (bool) ($choice['allowed'] ?? false), 'scope' => $choice['scope'] ?? null];
            }
        }
        unset($data['role'], $data['farm_ids'], $data['permissions']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Membership $membership */
        $membership = $this->getRecord();
        $members = app(Members::class);
        $roleBefore = $members->role($membership);
        ViewHealthCase::guard(fn () => $members->update($membership, $this->access));
        // A new role clears the changes; the boxes on screen were for the old role.
        if ($this->permissions !== [] && $roleBefore !== null && $roleBefore === $members->role($membership) && $roleBefore !== Role::OrgOwner) {
            /** @var User $user */
            $user = auth()->user();
            ViewHealthCase::guard(fn () => $members->savePermissions($membership, $this->permissions, $user));
        }
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reset_permissions')->label(__('actions.reset_permissions'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')->requiresConfirmation()
                ->visible(fn () => app(Members::class)->permissionChanges($this->getMembership()) !== [] && Gate::allows('update', $this->getMembership()))
                ->action(function (): void {
                    app(Members::class)->resetPermissions($this->getMembership());
                    $this->fillForm();
                    Notification::make()->success()->title(__('messages.permissions_reset'))->send();
                }),
        ];
    }

    private function getMembership(): Membership
    {
        /** @var Membership */
        return $this->getRecord();
    }
}
