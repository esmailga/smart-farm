<?php

namespace App\Filament\Org\Resources\CropCalendarResource\Pages;

use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Resources\CropCalendarResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCropCalendars extends ListRecords
{
    protected static string $resource = CropCalendarResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('alerts')
                ->label(__('actions.calendar_alerts'))
                ->icon(Heroicon::OutlinedBellAlert)
                ->visible(fn () => CropCalendarResource::canManageOrganizationCalendars())
                ->fillForm(fn () => ['stage_alert_days' => app(CropCalendars::class)->alertDays(tenant()->getTenantKey())])
                ->schema([
                    TextInput::make('stage_alert_days')->label(__('fields.stage_alert_days'))->helperText(__('fields.stage_alert_days_help'))
                        ->integer()->required()->minValue(0)->maxValue(365),
                ])
                ->action(function (array $data) {
                    /** @var Organization $organization */
                    $organization = Organization::query()->findOrFail(tenant()->getTenantKey());
                    $organization->setAttribute('stage_alert_days', (int) $data['stage_alert_days']);
                    $organization->save();
                    Notification::make()->success()->title(__('messages.saved'))->send();
                }),
            CreateAction::make(),
        ];
    }
}
