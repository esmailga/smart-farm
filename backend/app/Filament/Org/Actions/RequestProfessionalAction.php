<?php

namespace App\Filament\Org\Actions;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Notifications\ProfessionalsNotification;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Models\User;
use App\Support\Localization\Locales;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * "Request a doctor" and "Request an engineer". Always shown to members who may request;
 * pressing one opens the request form when a farm has a package or add-on that includes
 * the doctor (or engineer). Otherwise the owner goes to the plans on the billing page, and
 * anyone else is told the owner has been asked to add one.
 */
class RequestProfessionalAction
{
    public static function make(ProfessionalType $type, ?Farm $farm = null): Action
    {
        $professionals = app(Professionals::class);
        $organization = fn (): ?Organization => tenant() instanceof Organization ? tenant() : null;
        $user = fn (): ?User => auth()->user();
        /** @return list<string> */
        $farmIds = function () use ($professionals, $organization, $type, $farm): array {
            $ids = $organization() ? $professionals->requestableFarms($organization(), $type)->pluck('id')->all() : [];

            return $farm ? array_values(array_intersect($ids, [$farm->id])) : $ids;
        };
        $canBuy = fn (): bool => $organization() && $user() && app(AccessManager::class)->can($user(), $organization(), Permission::BillingManage);

        $kind = $type === ProfessionalType::Doctor ? 'doctor' : 'engineer';

        return Action::make("request_{$kind}")
            ->label(__("actions.request_{$kind}"))
            ->icon($type === ProfessionalType::Doctor ? Heroicon::OutlinedHeart : Heroicon::OutlinedWrenchScrewdriver)
            ->color($type === ProfessionalType::Doctor ? 'success' : 'info')
            ->visible(fn () => $organization() && $user() && app(AccessManager::class)->can($user(), $organization(), $type->requestPermission()))
            // No farm with the add-on: the owner goes straight to the plans.
            ->url(fn () => $farmIds() === [] && $canBuy() ? Billing::getUrl(['need' => $type->value]).'#plans' : null)
            ->modalWidth('2xl')
            ->modalHeading(fn () => $farmIds() === []
                ? __('messages.request_needs_add_on', ['type' => $type->getLabel()])
                : __("actions.request_{$kind}"))
            ->modalDescription(fn () => $farmIds() === [] ? __('messages.request_ask_owner', ['type' => $type->getLabel()]) : __('fields.request_help'))
            ->modalSubmitActionLabel(fn () => $farmIds() === [] ? __('actions.ask_owner') : __('actions.send_request'))
            ->fillForm(fn () => [
                'farm_ids' => $farm ? $farmIds() : (count($farmIds()) === 1 ? $farmIds() : []),
                'urgency' => RequestUrgency::Normal->value,
                'language' => $user()?->locale ?? app()->getLocale(),
            ])
            ->schema(fn () => $farmIds() === [] ? [] : [
                CheckboxList::make('farm_ids')->label(__('fields.farms'))->required()->columns(2)->live()
                    ->options(fn () => Farm::query()->whereIn('id', $farmIds())->orderBy('name')->pluck('name', 'id')->all())
                    ->helperText(__('fields.request_farms_help', ['type' => $type->getLabel()])),
                TextInput::make('crops')->label(__('fields.request_crops'))->maxLength(255),
                Textarea::make('details')->label(__("fields.request_details_{$kind}"))
                    ->required()->rows(4)->maxLength(5000),
                ...($type === ProfessionalType::Engineer ? [
                    CheckboxList::make('needs')->label(__('fields.request_needs'))->options(EngineerNeed::class)->columns(2),
                ] : [
                    Select::make('health_case_ids')->label(__('fields.request_cases'))->multiple()
                        ->options(fn (Get $get) => HealthCase::query()->whereIn('farm_id', (array) $get('farm_ids'))
                            ->where('status', '!=', CaseStatus::Closed->value)->with('farm')->orderByDesc('number')->get()
                            ->mapWithKeys(fn (HealthCase $c) => [$c->id => '#'.$c->number.' · '.$c->farm?->name.($c->description ? ' · '.str($c->description)->limit(40) : '')])->all()),
                ]),
                Select::make('urgency')->label(__('fields.urgency'))->options(RequestUrgency::class)->required()->selectablePlaceholder(false),
                Select::make('language')->label(__('fields.preferred_language'))
                    ->options(array_map(fn ($l) => $l['name'], Locales::SUPPORTED)),
            ])
            ->action(function (array $data) use ($professionals, $organization, $user, $farmIds, $type, $kind): void {
                if ($farmIds() === []) {
                    // Someone who can't buy: tell the owners what is needed.
                    Notifier::send($professionals->owners($organization()), new ProfessionalsNotification(
                        "needs_add_on_{$kind}",
                        organizationId: $organization()->id, askedBy: $user()->id,
                    ));
                    Notification::make()->success()->title(__('messages.owner_asked_for_add_on'))->send();

                    return;
                }
                ViewHealthCase::guard(fn () => $professionals->submit($organization(), $type, [
                    ...$data,
                    'farm_ids' => array_values($data['farm_ids'] ?? []),
                    'needs' => array_values(array_map(fn ($n) => $n instanceof EngineerNeed ? $n->value : $n, $data['needs'] ?? [])),
                    'health_case_ids' => array_values($data['health_case_ids'] ?? []),
                    'urgency' => $data['urgency'] instanceof RequestUrgency ? $data['urgency']->value : $data['urgency'],
                ], $user()));
                Notification::make()->success()->title(__('messages.request_sent'))->body(__('messages.request_sent_body'))->send();
            });
    }

    /** Whether the farm itself has what this kind of request needs. */
    public static function farmHas(Farm $farm, ProfessionalType $type): bool
    {
        return app(Entitlements::class)->enabled($farm, $type->addOn());
    }
}
