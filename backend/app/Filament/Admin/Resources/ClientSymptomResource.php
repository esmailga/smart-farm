<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Health\Enums\AffectedPart;
use App\Domains\Health\Models\Symptom;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientSymptomResource\Pages;
use App\Filament\Concerns\CatalogueSchema;
use App\Filament\Concerns\HealthSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Read-only view of organization-owned and customized symptoms across all organizations. */
class ClientSymptomResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = Symptom::class;

    protected static ?string $slug = 'client-symptoms';

    protected static string $translationKey = 'client_symptom';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNotNull('organization_id')
            ->whereNull('deleted_at')
            ->with(['organization', 'base']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_path')->label('')->disk('public')->imageSize(32),
                TextColumn::make('name')->label(__('fields.name'))->searchable(query: HealthSchema::nameSearch('symptoms'))
                    ->description(fn (Symptom $record) => $record->description ? str($record->description)->limit(80)->toString() : null),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable(),
                TextColumn::make('affected_part')->label(__('fields.affected_part'))->badge(),
                CatalogueSchema::sourceColumn(),
                CatalogueSchema::activeColumn(),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->since()->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                SelectFilter::make('affected_part')->label(__('fields.affected_part'))->options(AffectedPart::class),
                TernaryFilter::make('is_override')->label(__('fields.catalogue_source'))->nullable()->attribute('base_id'),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('updated_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()->columns(3)->schema([
                ImageEntry::make('image_path')->label('')->disk('public')->imageHeight(72)->visible(fn (Symptom $record) => filled($record->image_path)),
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('name')->label(__('fields.name')),
                TextEntry::make('code')->label(__('fields.code')),
                TextEntry::make('affected_part')->label(__('fields.affected_part'))->badge(),
                TextEntry::make('source')->label(__('fields.catalogue_source'))->badge()
                    ->state(fn (Symptom $record) => $record->isOverride() ? __('fields.catalogue_source_customised') : __('fields.catalogue_source_own'))
                    ->color(fn (Symptom $record) => $record->isOverride() ? 'warning' : 'success'),
                IconEntry::make('is_active')->label(__('fields.is_active'))->boolean(),
                TextEntry::make('base.name')->label(__('fields.base_item'))->placeholder('—'),
                TextEntry::make('updated_at')->label(__('fields.updated_at'))->dateTime(),
                TextEntry::make('description')->label(__('fields.description'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientSymptoms::route('/'),
            'view' => Pages\ViewClientSymptom::route('/{record}'),
        ];
    }
}
