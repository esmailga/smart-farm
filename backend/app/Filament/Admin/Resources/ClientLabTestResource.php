<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Filament\Admin\Concerns\ReadOnlyClientResource;
use App\Filament\Admin\Resources\ClientLabTestResource\Pages;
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

/** Read-only view of soil, water, and leaf lab tests across all organizations. */
class ClientLabTestResource extends Resource
{
    use ReadOnlyClientResource;
    use TranslatedResource;

    protected static ?string $model = LabTest::class;

    protected static ?string $slug = 'client-lab-tests';

    protected static string $translationKey = 'client_lab_test';

    protected static ?string $navigationGroupKey = 'client_data';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()
            ->whereNull('lab_tests.deleted_at')
            ->with(['organization', 'farm', 'landUnit', 'source'])
            ->withCount('results');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('kind')->label(__('fields.test_kind'))->badge(),
                TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable()
                    ->description(fn (LabTest $record) => $record->farm?->name),
                TextColumn::make('place')->label(__('fields.place'))->state(fn (LabTest $record) => $record->place()),
                TextColumn::make('lab_name')->label(__('fields.lab_name'))->placeholder('—')->searchable(),
                TextColumn::make('results_count')->label(__('sections.test_results')),
                TextColumn::make('sampled_on')->label(__('fields.sampled_on'))->date()->placeholder('—')->sortable(),
            ])
            ->filters([
                self::organizationFilter(),
                self::farmFilter(),
                SelectFilter::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class),
            ])
            ->recordActions([ViewAction::make()])
            ->defaultSort('sampled_on', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('sections.sample'))->columns(3)->schema([
                TextEntry::make('organization.name')->label(__('resources.organization.singular')),
                TextEntry::make('farm.name')->label(__('fields.farm')),
                TextEntry::make('kind')->label(__('fields.test_kind'))->badge(),
                TextEntry::make('place')->label(__('fields.place'))->state(fn (LabTest $record) => $record->place()),
                TextEntry::make('crop')->label(__('fields.crop'))->placeholder('—')
                    ->state(fn (LabTest $record) => $record->crop_id ? app(CropCatalogue::class)->byId($record->organization_id)->get($record->crop_id)['name'] ?? null : null),
                TextEntry::make('sampled_on')->label(__('fields.sampled_on'))->date()->placeholder('—'),
                TextEntry::make('lab_name')->label(__('fields.lab_name'))->placeholder('—'),
                TextEntry::make('texture')->label(__('fields.soil_texture'))->badge()->placeholder('—'),
                TextEntry::make('depth')->label(__('fields.depth_from'))->placeholder('—')
                    ->state(fn (LabTest $record) => $record->depth_from_cm !== null || $record->depth_to_cm !== null
                        ? trim(($record->depth_from_cm ?? '0').'–'.($record->depth_to_cm ?? '?').' cm')
                        : null),
                TextEntry::make('notes')->label(__('fields.notes'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('advice')->label(__('fields.advice'))->placeholder('—')->columnSpanFull(),
            ]),
            Section::make(__('sections.test_results'))->schema([
                RepeatableEntry::make('results')->label(__('sections.test_results'))->hiddenLabel()->placeholder('—')
                    ->state(fn (LabTest $record) => $record->results()->get()->map(fn (LabTestResult $r) => [
                        'measurement' => $r->measurement->getLabel(),
                        'method' => $r->method?->getLabel() ?? '—',
                        'value' => rtrim(rtrim((string) $r->value, '0'), '.').(($unit = $r->measurement->unit($record->kind)) ? ' '.$unit : ''),
                    ])->all())
                    ->table([
                        TableColumn::make(__('fields.measurement')),
                        TableColumn::make(__('fields.lab_method')),
                        TableColumn::make(__('fields.value')),
                    ])
                    ->schema([
                        TextEntry::make('measurement')->weight('medium'),
                        TextEntry::make('method'),
                        TextEntry::make('value'),
                    ]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientLabTests::route('/'),
            'view' => Pages\ViewClientLabTest::route('/{record}'),
        ];
    }
}
