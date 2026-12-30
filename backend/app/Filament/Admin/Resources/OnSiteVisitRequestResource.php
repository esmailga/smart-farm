<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestUrgency;
use App\Domains\Professionals\Enums\VisitRequestStatus;
use App\Domains\Professionals\Models\OnSiteVisitRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\OnSiteVisits;
use App\Domains\Professionals\Services\Professionals;
use App\Filament\Admin\Resources\OnSiteVisitRequestResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\OnSiteVisitRequestResource as OrgVisits;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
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
 * Platform admin view of all organizations' on-site visit requests: schedule and assign
 * a vetted professional, reschedule, mark completed, or decline.
 */
class OnSiteVisitRequestResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = OnSiteVisitRequest::class;

    protected static string $translationKey = 'on_site_visit_request';

    protected static ?string $navigationGroupKey = 'professionals';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $slug = 'on-site-visits';

    public static function getNavigationBadge(): ?string
    {
        $waiting = OnSiteVisitRequest::query()->withoutGlobalScopes()
            ->where('status', VisitRequestStatus::Open->value)
            ->count();

        return $waiting > 0 ? (string) $waiting : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('organization.name')->label(__('resources.organization.singular')),
            TextEntry::make('farm.governorate')->label(__('fields.governorate'))->placeholder('—'),
            ...OrgVisits::detailEntries(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $visits = app(OnSiteVisits::class);
        $professionals = app(Professionals::class);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['organization', 'farm', 'landUnit', 'healthCase', 'professional.user', 'preferredProfessional.user', 'requester']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('farm.name')->label(__('fields.farm'))->searchable(),
                TextColumn::make('type')->label(__('fields.request_type'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('urgency')->label(__('fields.urgency'))->badge(),
                TextColumn::make('preferred_date')->label(__('fields.preferred_date'))->date()->sortable(),
                TextColumn::make('scheduled_for')->label(__('fields.scheduled_for'))->dateTime()->placeholder('—')->sortable(),
                TextColumn::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('organization_id')
                    ->label(__('resources.organization.singular'))
                    ->relationship('organization', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('type')->label(__('fields.request_type'))->options(ProfessionalType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(VisitRequestStatus::class),
                SelectFilter::make('urgency')->label(__('fields.urgency'))->options(RequestUrgency::class),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('schedule')
                    ->label(fn (OnSiteVisitRequest $record) => __($record->status === VisitRequestStatus::Scheduled ? 'actions.reschedule_visit' : 'actions.schedule_visit'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->color('success')
                    ->visible(fn (OnSiteVisitRequest $record) => $record->status->isActive())
                    ->fillForm(fn (OnSiteVisitRequest $record) => [
                        'vetted_professional_id' => $record->vetted_professional_id ?? $record->preferred_professional_id,
                        'scheduled_for' => $record->scheduled_for ?? $record->preferred_date->setTime(9, 0),
                        'platform_note' => $record->platform_note,
                    ])
                    ->schema(fn (OnSiteVisitRequest $record) => [
                        Select::make('vetted_professional_id')
                            ->label(__('fields.assigned_professional'))
                            ->required()
                            ->searchable()
                            ->options(function () use ($record, $visits, $professionals): array {
                                $assignedToFarm = $record->farm
                                    ? $visits->assignedProfessionalsForFarm($record->farm, $record->type)->pluck('id')->all()
                                    : [];

                                return VettedProfessional::query()
                                    ->with('user')
                                    ->where('type', $record->type->value)
                                    ->where('status', ProfessionalStatus::Active->value)
                                    ->get()
                                    ->sortBy(fn (VettedProfessional $p) => [in_array($p->id, $assignedToFarm, true) ? 0 : 1, $p->user->name])
                                    ->mapWithKeys(fn (VettedProfessional $p) => [$p->id => collect([
                                        $p->user->name,
                                        in_array($p->id, $assignedToFarm, true) ? __('fields.assigned_to_farm') : null,
                                        $p->region,
                                        __('fields.workload_count', ['count' => $professionals->workload($p)]),
                                    ])->filter()->join(' · ')])
                                    ->all();
                            }),
                        DateTimePicker::make('scheduled_for')
                            ->label(__('fields.scheduled_for'))
                            ->required()
                            ->seconds(false),
                        Textarea::make('platform_note')
                            ->label(__('fields.platform_note'))
                            ->rows(3)
                            ->maxLength(2000),
                    ])
                    ->action(function (OnSiteVisitRequest $record, array $data) use ($visits): void {
                        $professional = VettedProfessional::query()->findOrFail($data['vetted_professional_id']);
                        ViewHealthCase::guard(fn () => $visits->schedule($record, $professional, $data['scheduled_for'], $data['platform_note'] ?? null, auth()->user()));
                        Notification::make()->success()->title(__('messages.visit_scheduled', ['name' => $professional->user->name]))->send();
                    }),
                Action::make('complete')
                    ->label(__('actions.complete_visit'))
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('info')
                    ->visible(fn (OnSiteVisitRequest $record) => $record->status === VisitRequestStatus::Scheduled)
                    ->schema([
                        Textarea::make('visit_summary')->label(__('fields.visit_summary'))->required()->rows(4)->maxLength(5000),
                    ])
                    ->action(function (OnSiteVisitRequest $record, array $data) use ($visits): void {
                        ViewHealthCase::guard(fn () => $visits->complete($record, $data['visit_summary'], auth()->user()));
                        Notification::make()->success()->title(__('messages.visit_completed'))->send();
                    }),
                Action::make('decline')
                    ->label(__('actions.decline_request'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('gray')
                    ->visible(fn (OnSiteVisitRequest $record) => $record->status->isActive())
                    ->schema([
                        Textarea::make('reason')->label(__('fields.platform_note'))->required()->rows(3)->maxLength(2000),
                    ])
                    ->action(function (OnSiteVisitRequest $record, array $data) use ($visits): void {
                        ViewHealthCase::guard(fn () => $visits->decline($record, $data['reason'], auth()->user()));
                        Notification::make()->success()->title(__('messages.request_answered'))->send();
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
