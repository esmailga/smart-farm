<?php

namespace App\Filament\Org\Resources\MembershipResource\Pages;

use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\MembershipResource;
use Filament\Resources\Pages\EditRecord;

class EditMembership extends EditRecord
{
    protected static string $resource = MembershipResource::class;

    /** @var array{role?: string|null, farm_ids?: list<string>} */
    private array $access = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Membership $membership */
        $membership = $this->getRecord();
        $members = app(Members::class);

        return [...$data, 'role' => $members->role($membership)?->value, 'farm_ids' => $members->farmIds($membership)];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->access = ['role' => $data['role'] ?? null, 'farm_ids' => array_values($data['farm_ids'] ?? [])];
        unset($data['role'], $data['farm_ids']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Membership $membership */
        $membership = $this->getRecord();
        ViewHealthCase::guard(fn () => app(Members::class)->update($membership, $this->access));
    }
}
