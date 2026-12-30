<?php

namespace App\Filament\Org\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitRequestStatus;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\OnSiteVisitRequestResource\Pages;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Physical on-site visit requests in the organization panel (and for platform-provided
 * doctors/engineers in their workspace to view and complete visits assigned to them).
 */
class OnSiteVisitRequestResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = OnSiteVisitRequest::class;

    protected static string $translationKey = 'on_site_visit_request';

    protected static ?string $navigationGroupKey = 'organization';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $slug = 'on-site-visits';

    protected static ?string $tenantOwnershipRelationshipName = 'organization';

    public static function getNavigationBadge(): ?string
    {
        $active = static::getEloquentQuery()
            ->whereIn('status', [VisitRequestStatus::Open->value, VisitRequestStatus::Scheduled->value])
            ->count();

        return $active > 0 ? (string) $active : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();
        $organization = tenant();
        if (! $user instanceof User || ! $organization instanceof Organization) {
            return $query;
        }

        $panelId = filament()->getCurrentPanel()?->getId();
        if (in_array($panelId, ['doctor', 'engineer'], true)) {
            $professional = app(AccessManager::class)->providedAs($user, $organization);
            if ($professional === null) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where('vetted_professional_id', $professional->id);
        }

        if ($user->is_platform_admin || app(AccessManager::class)->can($user, $organization, Permission::MembersManage)) {
            return $query;
        }

        $visits = app(OnSiteVisits::class);
        $doctorFarms = $visits->permittedFarms($user, $organization, ProfessionalType::Doctor)->pluck('id')->all();
        $engineerFarms = $visits->permittedFarms($user, $organization, ProfessionalType::Engineer)->pluck('id')->all();

        return $query->where(function (Builder $q) use ($user, $doctorFarms, $engineerFarms): void {
            $q->where('requested_by', $user->id);
            if ($doctorFarms !== []) {
                $q->orWhere(fn (Builder $sub) => $sub->where('type', ProfessionalType::Doctor->value)->whereIn('farm_id', $doctorFarms));
            }
            if ($engineerFarms !== []) {
                $q->orWhere(fn (Builder $sub) => $sub->where('type', ProfessionalType::Engineer->value)->whereIn('farm_id', $engineerFarms));
            }
        });
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components(static::detailEntries());
    }

    /** @return list<TextEntry> */
    public static function detailEntries(): array
    {
        return [
            TextEntry::make('type')->label(__('fields.request_type'))->badge(),
            TextEntry::make('status')->label(__('fields.status'))->badge(),
            TextEntry::make('farm.name')->label(__('fields.farm')),
            TextEntry::make('landUnit.name')->label(__('fields.section'))->placeholder(__('fields.whole_farm')),
            TextEntry::make('urgency')->label(__('fields.urgency'))->badge(),
            TextEntry::make('preferred_date')->label(__('fields.preferred_date'))->date(),
            TextEntry::make('preferred_time')->label(__('fields.preferred_time'))->badge(),
            TextEntry::make('scheduled_for')->label(__('fields.scheduled_for'))->dateTime()->placeholder('—'),
            TextEntry::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
            TextEntry::make('preferredProfessional.user.name')->label(__('fields.preferred_professional'))->placeholder('—')
                ->visible(fn (OnSiteVisitRequest $record) => $record->preferred_professional_id !== null),
            TextEntry::make('requester.name')->label(__('fields.requested_by'))->placeholder('—'),
            TextEntry::make('contact_name')->label(__('fields.contact_name'))->placeholder('—'),
            TextEntry::make('contact_phone')->label(__('fields.contact_phone'))->placeholder('—'),
            TextEntry::make('language')->label(__('fields.preferred_language'))->placeholder('—'),
            TextEntry::make('healthCase.number')->label(__('resources.health_case.singular'))
                ->formatStateUsing(fn ($state) => $state ? '#'.$state : null)
                ->placeholder('—')
                ->visible(fn (OnSiteVisitRequest $record) => $record->type === ProfessionalType::Doctor),
            TextEntry::make('needs')->label(__('fields.request_needs'))->columnSpanFull()
                ->visible(fn (OnSiteVisitRequest $record) => $record->type === ProfessionalType::Engineer)
                ->state(fn (OnSiteVisitRequest $record) => collect($record->needs ?? [])->map(fn ($n) => EngineerNeed::tryFrom($n)?->getLabel())->filter()->join(', ') ?: null)
                ->placeholder('—'),
            TextEntry::make('details')->label(__('fields.request_details'))->columnSpanFull(),
            TextEntry::make('platform_note')->label(__('fields.platform_note'))->columnSpanFull()
                ->visible(fn (OnSiteVisitRequest $record) => filled($record->platform_note)),
            TextEntry::make('visit_summary')->label(__('fields.visit_summary'))->columnSpanFull()
                ->visible(fn (OnSiteVisitRequest $record) => filled($record->visit_summary)),
            TextEntry::make('org_note')->label(__('fields.org_note'))->columnSpanFull()
                ->visible(fn (OnSiteVisitRequest $record) => filled($record->org_note)),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['farm', 'landUnit', 'healthCase', 'professional.user', 'preferredProfessional.user', 'requester']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')->label(__('fields.request_type'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('farm.name')->label(__('fields.farm'))->searchable(),
                TextColumn::make('preferred_date')->label(__('fields.preferred_date'))->date()->sortable(),
                TextColumn::make('scheduled_for')->label(__('fields.scheduled_for'))->dateTime()->placeholder('—')->sortable(),
                TextColumn::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
                TextColumn::make('urgency')->label(__('fields.urgency'))->badge(),
                TextColumn::make('requester.name')->label(__('fields.requested_by'))->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.request_type'))->options(ProfessionalType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(VisitRequestStatus::class),
                SelectFilter::make('urgency')->label(__('fields.urgency'))->options(RequestUrgency::class),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('complete_visit')
                    ->label(__('actions.complete_visit'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->visible(fn (OnSiteVisitRequest $record) => $record->status === VisitRequestStatus::Scheduled
                        && $record->professional?->user_id === auth()->id())
                    ->schema([
                        Textarea::make('visit_summary')->label(__('fields.visit_summary'))->required()->rows(4)->maxLength(5000),
                    ])
                    ->action(function (OnSiteVisitRequest $record, array $data): void {
                        ViewHealthCase::guard(fn () => app(OnSiteVisits::class)->complete($record, $data['visit_summary'], auth()->user()));
                        Notification::make()->success()->title(__('messages.visit_completed'))->send();
                    }),
                Action::make('cancel_visit')
                    ->label(__('actions.cancel_request'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->visible(fn (OnSiteVisitRequest $record) => filament()->getCurrentPanel()?->getId() === 'org'
                        && $record->status->isActive()
                        && ($record->requested_by === auth()->id() || app(OnSiteVisits::class)->canFollowUp(auth()->user(), $record)))
                    ->schema([
                        Textarea::make('org_note')->label(__('fields.org_note'))->rows(3)->maxLength(2000),
                    ])
                    ->action(function (OnSiteVisitRequest $record, array $data): void {
                        ViewHealthCase::guard(fn () => app(OnSiteVisits::class)->cancel($record, $data['org_note'] ?? null, auth()->user()));
                        Notification::make()->success()->title(__('messages.visit_cancelled'))->send();
                    }),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOnSiteVisitRequests::route('/'),
        ];
    }
}
