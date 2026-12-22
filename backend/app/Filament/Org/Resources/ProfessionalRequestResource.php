<?php

namespace App\Filament\Org\Resources;

use App\Domains\Health\Models\HealthCase;
use App\Domains\Professionals\Enums\EngineerNeed;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Enums\RequestStatus;
use App\Domains\Professionals\Models\ProfessionalRequest;
use App\Domains\Professionals\Services\Professionals;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Filament\Org\Resources\ProfessionalRequestResource\Pages;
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

/**
 * The organization's requests for a doctor or engineer from the platform, and who was
 * assigned. Replacing or releasing someone is asked for here and done by the platform.
 */
class ProfessionalRequestResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = ProfessionalRequest::class;

    protected static string $translationKey = 'professional_request';

    protected static ?string $navigationGroupKey = 'organization';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?string $tenantOwnershipRelationshipName = 'organization';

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
            TextEntry::make('farms')->label(__('fields.farms'))->state(fn (ProfessionalRequest $record) => $record->farms()->pluck('name')->join(', ')),
            TextEntry::make('urgency')->label(__('fields.urgency'))->badge(),
            TextEntry::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
            TextEntry::make('requester.name')->label(__('fields.requested_by'))->placeholder('—'),
            TextEntry::make('crops')->label(__('fields.request_crops'))->placeholder('—'),
            TextEntry::make('language')->label(__('fields.preferred_language'))->placeholder('—'),
            TextEntry::make('details')->label(__('fields.request_details'))->columnSpanFull(),
            TextEntry::make('needs')->label(__('fields.request_needs'))->columnSpanFull()
                ->visible(fn (ProfessionalRequest $record) => $record->type === ProfessionalType::Engineer)
                ->state(fn (ProfessionalRequest $record) => collect($record->needs ?? [])->map(fn ($n) => EngineerNeed::tryFrom($n)?->getLabel())->filter()->join(', ') ?: null)->placeholder('—'),
            TextEntry::make('health_case_ids')->label(__('fields.request_cases'))->columnSpanFull()
                ->visible(fn (ProfessionalRequest $record) => $record->type === ProfessionalType::Doctor)
                ->state(fn (ProfessionalRequest $record) => HealthCase::query()->withoutGlobalScopes()->whereIn('id', $record->health_case_ids ?? [])
                    ->orderBy('number')->pluck('number')->map(fn ($n) => '#'.$n)->join(', ') ?: null)->placeholder('—'),
            TextEntry::make('owner_note')->label(__('fields.owner_note'))->columnSpanFull()->visible(fn (ProfessionalRequest $record) => filled($record->owner_note)),
            TextEntry::make('platform_note')->label(__('fields.platform_note'))->columnSpanFull()->visible(fn (ProfessionalRequest $record) => filled($record->platform_note)),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['professional.user', 'requester']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')->label(__('fields.request_type'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('farms')->label(__('fields.farms'))->limitList(2)->listWithLineBreaks()
                    ->state(fn (ProfessionalRequest $record) => $record->farms()->pluck('name')->all()),
                TextColumn::make('professional.user.name')->label(__('fields.assigned_professional'))->placeholder('—'),
                TextColumn::make('urgency')->label(__('fields.urgency'))->badge(),
                TextColumn::make('requester.name')->label(__('fields.requested_by'))->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->label(__('fields.requested_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.request_type'))->options(ProfessionalType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(RequestStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                static::followUp('ask_replacement', Heroicon::OutlinedArrowPath, RequestStatus::Assigned,
                    fn (ProfessionalRequest $r, string $note, User $by) => app(Professionals::class)->askReplacement($r, $note, $by)),
                static::followUp('ask_release', Heroicon::OutlinedUserMinus, RequestStatus::Assigned,
                    fn (ProfessionalRequest $r, string $note, User $by) => app(Professionals::class)->askRelease($r, $note, $by)),
                Action::make('cancel_request')->label(__('actions.cancel_request'))->icon(Heroicon::OutlinedXMark)->color('gray')
                    ->visible(fn (ProfessionalRequest $record) => $record->status === RequestStatus::Open && app(Professionals::class)->canFollowUp(auth()->user(), $record))
                    ->requiresConfirmation()
                    ->action(function (ProfessionalRequest $record): void {
                        ViewHealthCase::guard(fn () => app(Professionals::class)->cancel($record, auth()->user()));
                        Notification::make()->success()->title(__('messages.request_cancelled'))->send();
                    }),
            ]);
    }

    /** @param \Closure(ProfessionalRequest, string, User): void $step */
    private static function followUp(string $name, Heroicon $icon, RequestStatus $from, \Closure $step): Action
    {
        return Action::make($name)->label(__("actions.{$name}"))->icon($icon)->color('warning')
            ->visible(fn (ProfessionalRequest $record) => $record->status === $from && app(Professionals::class)->canFollowUp(auth()->user(), $record))
            ->schema([Textarea::make('note')->label(__('fields.owner_note'))->required()->rows(3)->maxLength(2000)])
            ->action(function (ProfessionalRequest $record, array $data) use ($step): void {
                ViewHealthCase::guard(fn () => $step($record, $data['note'], auth()->user()));
                Notification::make()->success()->title(__('messages.request_sent_to_platform'))->send();
            });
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
