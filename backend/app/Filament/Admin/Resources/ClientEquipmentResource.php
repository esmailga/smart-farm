<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Equipment\Enums\EquipmentStatus;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Equipment\Models\MaintenanceLog;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientEquipmentResource\Pages;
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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only view of organizations' equipment and maintenance records. */
class ClientEquipmentResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = Equipment::class;

    protected static ?string $slug = 'client-equipment';

    protected static string $translationKey = 'client_equipment';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 8;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNull('equipment.deleted_at')
            ->with(['organization', 'farm', 'type'])
            ->withCount('maintenance');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable()
                    ->description(fn (Equipment $record) => collect([$record->type?->name, $record->make, $record->model])->filter()->implode(' · ')),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable()
                    ->description(fn (Equipment $record) => $record->farm?->name ?? __('fields.whole_organization')),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('current_hours')->label(__('fields.current_hours'))->placeholder('—'),
                TextColumn::make('maintenance_count')->label(__('resources.maintenance_log.plural')),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                self::farmFilter(),
                SelectFilter::make('status')->label(__('fields.status'))->options(EquipmentStatus::class),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('updated_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('sections.equipment_details'))->columns(3)->schema([
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextEntry::make('name')->label(__('fields.name')),
                TextEntry::make('type.name')->label(__('fields.equipment_type'))->placeholder('—'),
                TextEntry::make('status')->label(__('fields.status'))->badge(),
                TextEntry::make('code')->label(__('fields.code'))->placeholder('—'),
                TextEntry::make('make')->label(__('fields.make'))->placeholder('—'),
                TextEntry::make('model')->label(__('fields.equipment_model'))->placeholder('—'),
                TextEntry::make('serial_number')->label(__('fields.serial_number'))->placeholder('—'),
                TextEntry::make('year')->label(__('fields.year'))->placeholder('—'),
                TextEntry::make('current_hours')->label(__('fields.current_hours'))->placeholder('—'),
                TextEntry::make('service_interval_hours')->label(__('fields.service_interval_hours'))->placeholder('—'),
                TextEntry::make('notes')->label(__('fields.notes'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('resources.maintenance_log.plural'))->schema([
                RepeatableEntry::make('maintenance')->label(__('resources.maintenance_log.plural'))->hiddenLabel()->placeholder('—')
                    ->state(fn (Equipment $record) => $record->maintenance()->withoutGlobalScopes()->orderByDesc('performed_on')->limit(50)->get()->map(fn (MaintenanceLog $m) => [
                        'date' => $m->performed_on?->toDateString() ?? '—',
                        'kind' => $m->kind->getLabel(),
                        'hours' => $m->hours !== null ? (string) $m->hours : '—',
                        'cost' => number_format((float) $m->total_cost, 2).' '.$m->currency,
                        'description' => $m->description ?: '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.date')),
                        TableColumn::make(__('fields.type')),
                        TableColumn::make(__('fields.current_hours')),
                        TableColumn::make(__('fields.total_cost')),
                        TableColumn::make(__('fields.description')),
                    ])
                    ->schema([
                        TextEntry::make('date'),
                        TextEntry::make('kind')->badge(),
                        TextEntry::make('hours'),
                        TextEntry::make('cost'),
                        TextEntry::make('description'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientEquipment::route('/'),
            'view' => Pages\ViewClientEquipment::route('/{record}'),
        ];
    }
}
