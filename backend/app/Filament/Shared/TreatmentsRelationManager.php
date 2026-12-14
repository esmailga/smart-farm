<?php

namespace App\Filament\Shared;

use App\Domains\Health\Models\Treatment;
use App\Filament\Concerns\HealthSchema;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Treatment options of a condition, in the admin panel (global conditions) and the
 * organization panel (its own and customised conditions). Changing them needs the
 * right to change the condition.
 */
class TreatmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'treatments';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.treatment.plural');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(HealthSchema::treatmentFields(static::organizationId()));
    }

    public function table(Table $table): Table
    {
        $organizationId = static::organizationId();

        return $table
            ->modelLabel(__('resources.treatment.singular'))
            ->pluralModelLabel(__('resources.treatment.plural'))
            ->modifyQueryUsing(fn ($query) => $query->with('lines'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name')),
                TextColumn::make('kind')->label(__('fields.treatment_kind'))->badge(),
                TextColumn::make('lines')->label(__('fields.treatment_lines'))->listWithLineBreaks()->placeholder('—')
                    ->state(fn (Treatment $record) => $record->lines->map(fn ($line) => HealthSchema::lineSummary($line, $organizationId))->all()),
            ])
            ->headerActions([CreateAction::make()->visible(fn () => $this->canChange())])
            ->recordActions([
                EditAction::make()->visible(fn () => $this->canChange()),
                DeleteAction::make()->visible(fn () => $this->canChange()),
            ])
            ->defaultSort('sort');
    }

    private function canChange(): bool
    {
        return ! $this->isReadOnly() && Gate::allows('update', $this->getOwnerRecord());
    }

    private static function organizationId(): ?string
    {
        return tenancy()->initialized ? (string) tenant()->getTenantKey() : null;
    }
}
