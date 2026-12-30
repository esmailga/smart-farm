<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\ClientRecord;
use App\Domains\Blueprints\Services\ClientRecords;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\ClientRecordResource\Pages;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/** Every crop, calendar and plan clients wrote or changed, and how it differs from the blueprint. Read only. */
class ClientRecordResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = ClientRecord::class;

    protected static ?string $slug = 'client-plans';

    protected static string $translationKey = 'client_record';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['organization', 'farm', 'crop']))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->state(fn (ClientRecord $record) => self::title($record))
                    ->description(fn (ClientRecord $record) => $record->kind->getLabel())
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('client_records.name', 'ilike', '%'.$search.'%')),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))
                    ->description(fn (ClientRecord $record) => $record->farm->name ?? __('fields.whole_organization')),
                TextColumn::make('crop.name')->label(__('fields.crop')),
                TextColumn::make('differences')->label(__('fields.blueprint_differences'))->badge()
                    ->state(function (ClientRecord $record): string {
                        $count = app(ClientRecords::class)->differences($record);

                        return match ($count) {
                            null => __('blueprints.own'),
                            0 => __('blueprints.no_differences'),
                            default => __('blueprints.differences', ['count' => $count]),
                        };
                    })
                    ->color(fn (string $state) => match ($state) {
                        __('blueprints.own') => 'info', __('blueprints.no_differences') => 'gray', default => 'warning',
                    }),
                TextColumn::make('changed_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('kind')->label(__('fields.type'))->options(BlueprintKind::class),
                SelectFilter::make('organization_id')->label(__('resources.organization.singular'))->searchable()
                    ->options(fn () => Organization::query()->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops()),
                TernaryFilter::make('from_blueprint')->label(__('fields.from_blueprint'))->nullable()->attribute('source_id'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('changed_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('kind')->label(__('fields.type')),
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextEntry::make('crop.name')->label(__('fields.crop')),
                TextEntry::make('source_id')->label(__('fields.blueprint'))->placeholder(__('blueprints.own'))
                    ->formatStateUsing(fn () => __('blueprints.based_on_platform')),
                TextEntry::make('changed_at')->label(__('fields.updated_at'))->dateTime(),
            ]),
            Section::make(__('sections.blueprint_comparison'))->schema([
                RepeatableEntry::make('comparison')->label(__('sections.blueprint_comparison'))->hiddenLabel()->state(fn (ClientRecord $record) => app(ClientRecords::class)->compare($record))
                    ->table([
                        TableColumn::make(__('fields.plan_line')),
                        TableColumn::make(__('fields.blueprint_version')),
                        TableColumn::make(__('fields.client_version')),
                        TableColumn::make(__('fields.status')),
                    ])
                    ->schema([
                        TextEntry::make('line')->weight('medium'),
                        TextEntry::make('blueprint')->placeholder('—'),
                        TextEntry::make('client')->placeholder('—'),
                        TextEntry::make('state')->badge()->formatStateUsing(fn (string $state) => __('blueprints.states.'.$state))
                            ->color(fn (string $state) => match ($state) {
                                'changed', 'removed' => 'warning', 'added', 'own' => 'info', 'waiting' => 'primary', default => 'gray',
                            }),
                    ]),
            ]),
            Section::make(__('sections.blueprint_history'))->schema([
                RepeatableEntry::make('history')->label(__('sections.blueprint_history'))->hiddenLabel()->placeholder(__('blueprints.no_history'))
                    ->state(fn (ClientRecord $record) => app(ClientRecords::class)->history($record)->map(fn (Activity $activity) => [
                        'at' => $activity->created_at, 'user' => $activity->causer?->getAttribute('name'), 'event' => $activity->event,
                        'part' => $activity->subject_id === $record->id ? 'record' : 'line',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.created_at')),
                        TableColumn::make(__('fields.user')),
                        TableColumn::make(__('fields.event')),
                        TableColumn::make(__('fields.subject')),
                    ])
                    ->schema([
                        TextEntry::make('at')->dateTime(),
                        TextEntry::make('user')->placeholder(__('fields.system')),
                        TextEntry::make('event')->badge()->color('gray')->formatStateUsing(fn (?string $state) => $state ? __('activity.events.'.$state) : '-'),
                        TextEntry::make('part')->formatStateUsing(fn (string $state) => __('blueprints.parts.'.$state)),
                    ]),
            ]),
        ]);
    }

    /** A calendar has no name of its own: it goes by its kind. */
    public static function title(ClientRecord $record): string
    {
        return $record->title() ?? $record->kind->getLabel();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientRecords::route('/'),
            'view' => Pages\ViewClientRecord::route('/{record}'),
        ];
    }
}
