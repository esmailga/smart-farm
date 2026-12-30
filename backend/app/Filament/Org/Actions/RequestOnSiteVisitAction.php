<?php

namespace App\Filament\Org\Actions;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitTimeSlot;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Notifications\OnSiteVisitNotification;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Org\Pages\Billing;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Models\User;
use App\Support\Localization\Locales;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * "Request plant protection engineer visit" / "Request agricultural engineer visit".
 * Shown in the organization panel to members who hold the matching visit-request permission
 * (on the target farm when one is known, or on at least one farm of the organization).
 */
class RequestOnSiteVisitAction
{
    public static function make(
        ProfessionalType $type,
        ?Farm $farm = null,
        ?HealthCase $healthCase = null,
        ?EngineerNeed $defaultNeed = null,
    ): Action {
        $visits = app(OnSiteVisits::class);
        $organization = fn (): ?Organization => tenant() instanceof Organization ? tenant() : null;
        $user = fn (): ?User => auth()->user();

        $resolvedFarm = fn (): ?Farm => $farm ?? ($healthCase !== null
            ? Farm::query()->withoutGlobalScopes()->find($healthCase->farm_id)
            : null);

        /** @return list<string> */
        $permittedIds = function () use ($visits, $organization, $user, $type, $resolvedFarm): array {
            if (! $organization() || ! $user()) {
                return [];
            }
            $ids = $visits->permittedFarms($user(), $organization(), $type)->pluck('id')->all();
            $target = $resolvedFarm();

            return $target ? array_values(array_intersect($ids, [$target->id])) : $ids;
        };

        /** @return list<string> */
        $requestableIds = function () use ($visits, $organization, $user, $type, $resolvedFarm): array {
            if (! $organization() || ! $user()) {
                return [];
            }
            $ids = $visits->requestableFarms($user(), $organization(), $type)->pluck('id')->all();
            $target = $resolvedFarm();

            return $target ? array_values(array_intersect($ids, [$target->id])) : $ids;
        };

        $canBuy = fn (): bool => $organization() && $user() && app(AccessManager::class)->can($user(), $organization(), Permission::BillingManage);
        $kind = $type === ProfessionalType::Doctor ? 'doctor' : 'engineer';

        return Action::make("request_{$kind}_visit")
            ->label(__("actions.request_{$kind}_visit"))
            ->icon(Heroicon::OutlinedMapPin)
            ->color($type === ProfessionalType::Doctor ? 'success' : 'info')
            ->visible(fn (): bool => filament()->getCurrentPanel()?->getId() === 'org' && $permittedIds() !== [])
            ->url(fn (): ?string => $requestableIds() === [] && $canBuy() ? Billing::getUrl(['need' => $type->value]).'#plans' : null)
            ->modalWidth('2xl')
            ->modalHeading(fn (): string => $requestableIds() === []
                ? __('messages.visit_needs_add_on_title', ['type' => $type->getLabel()])
                : __("actions.request_{$kind}_visit"))
            ->modalDescription(fn (): string => $requestableIds() === []
                ? __('messages.request_ask_owner', ['type' => $type->getLabel()])
                : __('fields.visit_request_help'))
            ->modalSubmitActionLabel(fn (): string => $requestableIds() === [] ? __('actions.ask_owner') : __('actions.send_request'))
            ->fillForm(fn () => [
                'farm_id' => $resolvedFarm()?->id ?? (count($requestableIds()) === 1 ? $requestableIds()[0] : null),
                'land_unit_id' => $healthCase?->land_unit_id,
                'health_case_id' => $healthCase?->id,
                'needs' => $defaultNeed ? [$defaultNeed->value] : [],
                'preferred_date' => now()->addDay()->toDateString(),
                'preferred_time' => VisitTimeSlot::Morning->value,
                'urgency' => $healthCase?->priority?->value === 'urgent' ? RequestUrgency::Urgent->value : RequestUrgency::Normal->value,
                'contact_name' => $user()?->name,
                'contact_phone' => $user()?->phone,
                'language' => $user()?->locale ?? app()->getLocale(),
            ])
            ->schema(fn () => $requestableIds() === [] ? [] : [
                Select::make('farm_id')
                    ->label(__('fields.farm'))
                    ->required()
                    ->live()
                    ->disabled(fn () => $resolvedFarm() !== null)
                    ->dehydrated()
                    ->options(fn () => Farm::query()->whereIn('id', $requestableIds())->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('land_unit_id')
                    ->label(__('fields.section'))
                    ->placeholder(__('fields.whole_farm'))
                    ->searchable()
                    ->options(fn (Get $get) => filled($get('farm_id'))
                        ? LandUnit::query()->where('farm_id', $get('farm_id'))->orderBy('name')->pluck('name', 'id')->all()
                        : []),
                ...($type === ProfessionalType::Doctor ? [
                    Select::make('health_case_id')
                        ->label(__('resources.health_case.singular'))
                        ->placeholder('—')
                        ->searchable()
                        ->disabled(fn () => $healthCase !== null)
                        ->dehydrated()
                        ->options(fn (Get $get) => filled($get('farm_id'))
                            ? HealthCase::query()->where('farm_id', $get('farm_id'))
                                ->where('status', '!=', CaseStatus::Closed->value)
                                ->orderByDesc('number')->get()
                                ->mapWithKeys(fn (HealthCase $c) => [$c->id => '#'.$c->number.($c->description ? ' · '.str($c->description)->limit(45) : '')])
                                ->all()
                            : []),
                ] : [
                    CheckboxList::make('needs')
                        ->label(__('fields.request_needs'))
                        ->options(EngineerNeed::class)
                        ->columns(2),
                ]),
                DatePicker::make('preferred_date')
                    ->label(__('fields.preferred_date'))
                    ->minDate(today())
                    ->required(),
                Select::make('preferred_time')
                    ->label(__('fields.preferred_time'))
                    ->options(VisitTimeSlot::class)
                    ->required()
                    ->selectablePlaceholder(false),
                Select::make('urgency')
                    ->label(__('fields.urgency'))
                    ->options(RequestUrgency::class)
                    ->required()
                    ->selectablePlaceholder(false),
                Select::make('preferred_professional_id')
                    ->label(__('fields.preferred_professional'))
                    ->placeholder(__('fields.any_platform_professional'))
                    ->visible(function (Get $get) use ($visits, $type): bool {
                        if (! filled($get('farm_id'))) {
                            return false;
                        }
                        $selected = Farm::query()->withoutGlobalScopes()->find($get('farm_id'));

                        return $selected !== null && $visits->assignedProfessionalsForFarm($selected, $type)->isNotEmpty();
                    })
                    ->options(function (Get $get) use ($visits, $type): array {
                        if (! filled($get('farm_id'))) {
                            return [];
                        }
                        $selected = Farm::query()->withoutGlobalScopes()->find($get('farm_id'));

                        return $selected
                            ? $visits->assignedProfessionalsForFarm($selected, $type)
                                ->mapWithKeys(fn (VettedProfessional $p) => [$p->id => $p->user->name])
                                ->all()
                            : [];
                    }),
                TextInput::make('contact_name')
                    ->label(__('fields.contact_name'))
                    ->maxLength(120),
                TextInput::make('contact_phone')
                    ->label(__('fields.contact_phone'))
                    ->tel()
                    ->maxLength(40),
                Select::make('language')
                    ->label(__('fields.preferred_language'))
                    ->options(array_map(fn ($l) => $l['name'], Locales::SUPPORTED)),
                Textarea::make('details')
                    ->label(__("fields.visit_details_{$kind}"))
                    ->required()
                    ->rows(4)
                    ->maxLength(5000),
            ])
            ->action(function (array $data) use ($visits, $organization, $user, $requestableIds, $type, $kind, $resolvedFarm, $healthCase): void {
                if ($requestableIds() === []) {
                    Notifier::send($visits->owners($organization()), new OnSiteVisitNotification(
                        "needs_add_on_{$kind}",
                        organizationId: $organization()->id,
                        askedBy: $user()->id,
                    ));
                    Notification::make()->success()->title(__('messages.owner_asked_for_add_on'))->send();

                    return;
                }

                $targetFarm = $resolvedFarm() ?? Farm::query()->findOrFail($data['farm_id']);
                ViewHealthCase::guard(fn () => $visits->submit($organization(), $targetFarm, $type, [
                    ...$data,
                    'health_case_id' => $healthCase?->id ?? ($data['health_case_id'] ?? null),
                    'preferred_time' => $data['preferred_time'] instanceof VisitTimeSlot ? $data['preferred_time']->value : ($data['preferred_time'] ?? null),
                    'urgency' => $data['urgency'] instanceof RequestUrgency ? $data['urgency']->value : ($data['urgency'] ?? null),
                    'needs' => array_values(array_map(fn ($n) => $n instanceof EngineerNeed ? $n->value : $n, $data['needs'] ?? [])),
                ], $user()));

                Notification::make()->success()
                    ->title(__('messages.visit_request_sent'))
                    ->body(__('messages.visit_request_sent_body'))
                    ->send();
            });
    }
}
