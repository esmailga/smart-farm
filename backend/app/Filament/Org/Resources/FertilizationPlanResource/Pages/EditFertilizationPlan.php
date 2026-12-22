<?php

namespace App\Filament\Org\Resources\FertilizationPlanResource\Pages;

use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Filament\Org\Resources\FertilizationPlanResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditFertilizationPlan extends EditRecord
{
    protected static string $resource = FertilizationPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            FertilizationPlanResource::approveAction()->record($this->getRecord()),
            FertilizationPlanResource::recalculateAction()->record($this->getRecord()),
            FertilizationPlanResource::taskAction()->record($this->getRecord()),
            DeleteAction::make(),
        ];
    }

    public function getSubheading(): ?string
    {
        /** @var FertilizationPlan $plan */
        $plan = $this->getRecord();

        return match ($plan->approvalState()) {
            'approved' => __('messages.plan_approved_by', ['name' => $plan->approver?->name ?? '', 'date' => $plan->approved_at?->translatedFormat('j F Y')]),
            'changed' => __('messages.plan_changed_after_approval', ['name' => $plan->approver?->name ?? '', 'date' => $plan->approved_at?->translatedFormat('j F Y')]),
            default => __('messages.plan_not_approved'),
        };
    }
}
