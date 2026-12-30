<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Health\Enums\ConditionType;
use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\HealthConditionSymptom;
use App\Domains\Health\Models\Treatment;
use App\Domains\Health\Services\KnowledgeBase;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientHealthConditionResource\Pages;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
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

/** Read-only view of organization-owned and customized diseases/pests and their treatments. */
class ClientHealthConditionResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = HealthCondition::class;

    protected static ?string $slug = 'client-health-conditions';

    protected static string $translationKey = 'client_health_condition';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static ?int $navigationSort = 3;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNotNull('organization_id')
            ->whereNull('deleted_at')
            ->with(['organization', 'base'])
            ->withCount(['symptomLinks', 'treatments']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('health_conditions'))
                    ->description(fn (HealthCondition $record) => HealthSchema::scientificName($record)),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                HealthSchema::typeColumn(),
                TextColumn::make('symptom_links_count')->label(__('fields.symptoms_count')),
                TextColumn::make('treatments_count')->label(__('fields.treatments_count')),
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                SelectFilter::make('type')->label(__('fields.condition_type'))->options(ConditionType::class),
                TernaryFilter::make('is_override')->label(__('fields.catalogue_source'))->nullable()->attribute('base_id'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('updated_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('sections.condition_details'))->columns(3)->schema([
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('name')->label(__('fields.name')),
                TextEntry::make('type')->label(__('fields.condition_type'))->badge(),
                TextEntry::make('scientific_name')->label(__('fields.scientific_name'))->placeholder('—')->extraAttributes(['dir' => 'ltr']),
                TextEntry::make('source')->label(__('fields.catalogue_source'))->badge()
                    ->state(fn (HealthCondition $record) => $record->isOverride() ? __('fields.catalogue_source_customised') : __('fields.catalogue_source_own'))
                    ->color(fn (HealthCondition $record) => $record->isOverride() ? 'warning' : 'success'),
                IconEntry::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextEntry::make('crops')->label(__('fields.crops'))->badge()
                    ->state(fn (HealthCondition $record) => HealthSchema::cropNames($record, $record->organization_id) ?: [__('fields.any_crop')]),
                ImageEntry::make('image_path')->label(__('fields.picture'))->disk('public')->visible(fn (HealthCondition $record) => $record->image_path !== null),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('favourable_conditions')->label(__('fields.favourable_conditions'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('management')->label(__('fields.management'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('fields.condition_symptoms'))->schema([
                RepeatableEntry::make('symptomLinks')->label(__('fields.condition_symptoms'))->hiddenLabel()->placeholder('—')
                    ->state(function (HealthCondition $record): array {
                        $symptoms = app(KnowledgeBase::class)->symptoms($record->organization_id, withInactive: true);
                        $weights = HealthSchema::weightOptions();

                        return $record->symptomLinks()->orderByDesc('weight')->get()->map(fn (HealthConditionSymptom $link) => [
                            'symptom' => $symptoms->get($link->symptom_id)?->name ?? '—',
                            'part' => $symptoms->get($link->symptom_id)?->affected_part->getLabel() ?? '—',
                            'weight' => $weights[$link->weight] ?? (string) $link->weight,
                        ])->all();
                    })
                    ->table([
                        TableColumn::make(__('fields.symptom')),
                        TableColumn::make(__('fields.affected_part')),
                        TableColumn::make(__('fields.symptom_weight')),
                    ])
                    ->schema([
                        TextEntry::make('symptom'),
                        TextEntry::make('part'),
                        TextEntry::make('weight'),
                    ]),
            ]),
            Section::make(__('resources.treatment.plural'))->schema([
                RepeatableEntry::make('treatments')->label(__('resources.treatment.plural'))->hiddenLabel()->placeholder('—')
                    ->state(fn (HealthCondition $record) => $record->treatments()->with('lines')->get()->map(fn (Treatment $t) => [
                        'name' => $t->name,
                        'kind' => $t->kind->getLabel(),
                        'lines' => $t->lines->map(fn ($line) => HealthSchema::lineSummary($line, $record->organization_id))->implode("\n") ?: '—',
                        'notes' => $t->notes ?: '—',
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.name')),
                        TableColumn::make(__('fields.treatment_kind')),
                        TableColumn::make(__('fields.treatment_lines')),
                        TableColumn::make(__('fields.notes')),
                    ])
                    ->schema([
                        TextEntry::make('name')->weight('medium'),
                        TextEntry::make('kind')->badge(),
                        TextEntry::make('lines'),
                        TextEntry::make('notes'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientHealthConditions::route('/'),
            'view' => Pages\ViewClientHealthCondition::route('/{record}'),
        ];
    }
}
