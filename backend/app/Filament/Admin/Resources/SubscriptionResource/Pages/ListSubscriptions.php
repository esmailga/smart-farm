<?php

namespace App\Filament\Admin\Resources\SubscriptionResource\Pages;

use App\Domains\Billing\Services\BillingSettings;
use App\Domains\Billing\Services\Trials;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\SubscriptionResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

class ListSubscriptions extends ListRecords
{
    protected static string $resource = SubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('trial')
                ->label(__('billing.start_trial_admin'))
                ->icon(Heroicon::OutlinedGift)
                ->color('info')
                ->modalDescription(__('billing.start_trial_admin_help'))
                ->fillForm(fn () => ['days' => app(BillingSettings::class)->trialDays()])
                ->schema([
                    Select::make('organization_id')->label(__('resources.organization.singular'))
                        ->options(fn () => Organization::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()->required()->live()->afterStateUpdated(fn (Set $set) => $set('farm_id', null)),
                    Select::make('farm_id')->label(__('fields.farm'))->required()
                        ->options(fn (Get $get) => Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')
                            ->where('organization_id', $get('organization_id'))->orderBy('name')->pluck('name', 'id')->all()),
                    TextInput::make('days')->label(__('fields.trial_days'))->numeric()->integer()->minValue(1)->maxValue(365)->required(),
                ])
                ->action(function (array $data): void {
                    $farm = Farm::query()->withoutGlobalScopes()->findOrFail($data['farm_id']);
                    ViewHealthCase::guard(fn () => app(Trials::class)->start($farm, auth()->user(), (int) $data['days']));
                    Notification::make()->success()->title(__('billing.trial_started'))->send();
                }),
            CreateAction::make(),
        ];
    }
}
