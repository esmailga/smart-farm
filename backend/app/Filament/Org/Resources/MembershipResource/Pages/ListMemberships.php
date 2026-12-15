<?php

namespace App\Filament\Org\Resources\MembershipResource\Pages;

use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\MembershipResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ListMemberships extends ListRecords
{
    protected static string $resource = MembershipResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label(__('actions.add_member'))
                ->icon(Heroicon::OutlinedUserPlus)
                ->visible(fn () => Gate::allows('create', Membership::class))
                ->modalWidth('2xl')
                ->schema([
                    TextInput::make('email')->label(__('fields.email'))->email()->required()->maxLength(255),
                    TextInput::make('name')->label(__('fields.name'))->maxLength(255)->helperText(__('fields.new_member_name_help')),
                    ...MembershipResource::accessFields(),
                    Select::make('membership_type')->label(__('fields.membership_type'))->options(MembershipType::class)
                        ->default(MembershipType::Member->value)->required(),
                    DateTimePicker::make('expires_at')->label(__('fields.expires_at'))->helperText(__('fields.expires_at_help'))->minDate(now()),
                ])
                ->action(function (array $data): void {
                    /** @var Organization $organization */
                    $organization = tenant();
                    $data['membership_type'] = $data['membership_type'] instanceof MembershipType ? $data['membership_type']->value : $data['membership_type'];
                    $result = ViewHealthCase::guard(fn () => app(Members::class)->add($organization, [...$data, 'farm_ids' => array_values($data['farm_ids'] ?? [])], auth()->user()));
                    $notification = Notification::make()->success()->title(__('messages.member_added'));
                    if ($result['password']) {
                        $notification->body(__('messages.member_temporary_password', ['email' => $data['email'], 'password' => $result['password']]))->persistent();
                    }
                    $notification->send();
                }),
        ];
    }
}
