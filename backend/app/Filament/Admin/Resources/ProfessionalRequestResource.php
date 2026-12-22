<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestStatus;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\Professionals;
use App\Filament\Admin\Resources\ProfessionalRequestResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\ProfessionalRequestResource as OrgRequests;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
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
 * Every organization's requests for a doctor or engineer. The platform admin assigns a vetted
 * professional of the matching kind, declines, or handles a replacement or release.
 */
class ProfessionalRequestResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = ProfessionalRequest::class;

    protected static string $translationKey = 'professional_request';

    protected static ?string $navigationGroupKey = 'professionals';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    public static function getNavigationBadge(): ?string
    {
        $waiting = ProfessionalRequest::query()->withoutGlobalScopes()
            ->whereIn('status', [RequestStatus::Open->value, RequestStatus::ReplacementRequested->value, RequestStatus::ReleaseRequested->value])->count();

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
            ...OrgRequests::detailEntries(),
        ]);
    }

    public static function table(Table $table): Table
    {
        $professionals = app(Professionals::class);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['professional.user', 'requester', 'organization']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('type')->label(__('fields.request_type'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('urgency')->label(__('fields.urgency'))->badge(),
                TextColumn::make('farms')->label(__('fields.farms'))->limitList(2)->listWithLineBreaks()
                    ->state(fn (ProfessionalRequest $record) => $record->farms()->pluck('name')->all()),
                TextColumn::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('fields.requested_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.request_type'))->options(ProfessionalType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(RequestStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('assign')
                    ->label(fn (ProfessionalRequest $record) => __($record->status === RequestStatus::ReplacementRequested ? 'actions.assign_replacement' : 'actions.assign_professional'))
                    ->icon(Heroicon::OutlinedUserPlus)->color('success')
                    ->visible(fn (ProfessionalRequest $record) => in_array($record->status, [RequestStatus::Open, RequestStatus::ReplacementRequested], true))
                    ->schema(fn (ProfessionalRequest $record) => [
                        Select::make('vetted_professional_id')->label(__('fields.assigned_professional'))->required()->searchable()
                            ->helperText(__('fields.assign_help'))
                            ->options(VettedProfessional::query()->with('user')->where('type', $record->type->value)
                                ->where('status', ProfessionalStatus::Active->value)
                                ->when($record->vetted_professional_id, fn ($q) => $q->whereKeyNot($record->vetted_professional_id))
                                ->get()->sortBy('user.name')
                                ->mapWithKeys(fn (VettedProfessional $p) => [$p->id => collect([
                                    $p->user->name, $p->region, implode('/', $p->languages ?? []) ?: null,
                                    __('fields.workload_count', ['count' => $professionals->workload($p)]),
                                ])->filter()->join(' · ')])->all()),
                    ])
                    ->action(function (ProfessionalRequest $record, array $data) use ($professionals): void {
                        $professional = VettedProfessional::query()->findOrFail($data['vetted_professional_id']);
                        ViewHealthCase::guard(fn () => $professionals->assign($record, $professional, auth()->user()));
                        Notification::make()->success()->title(__('messages.request_assigned', ['name' => $professional->user->name]))->send();
                    }),
                Action::make('decline')
                    ->label(fn (ProfessionalRequest $record) => __($record->status === RequestStatus::Open ? 'actions.decline_request' : 'actions.keep_as_is'))
                    ->icon(Heroicon::OutlinedXCircle)->color('gray')
                    ->visible(fn (ProfessionalRequest $record) => $record->status->waitsForPlatform())
                    ->schema([Textarea::make('reason')->label(__('fields.platform_note'))->required()->rows(3)])
                    ->action(function (ProfessionalRequest $record, array $data) use ($professionals): void {
                        ViewHealthCase::guard(fn () => $professionals->decline($record, $data['reason'], auth()->user()));
                        Notification::make()->success()->title(__('messages.request_answered'))->send();
                    }),
                Action::make('release')->label(__('actions.release_professional'))->icon(Heroicon::OutlinedUserMinus)->color('danger')
                    ->visible(fn (ProfessionalRequest $record) => $record->status->hasProfessional())
                    ->requiresConfirmation()->modalDescription(__('messages.release_professional_help'))
                    ->action(function (ProfessionalRequest $record) use ($professionals): void {
                        ViewHealthCase::guard(fn () => $professionals->release($record, auth()->user()));
                        Notification::make()->success()->title(__('messages.professional_released'))->send();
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
            'index' => Pages\ListProfessionalRequests::route('/'),
        ];
    }
}
