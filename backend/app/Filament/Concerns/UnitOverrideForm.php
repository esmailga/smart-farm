<?php

namespace App\Filament\Concerns;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Reference\Models\Unit;
use App\Domains\Reference\Models\UnitOverride;
use App\Filament\Rules\UnitOverrideScope;
use App\Models\User;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Shared form pieces for local unit sizes (organization and admin panels). */
final class UnitOverrideForm
{
    public static function unitSelect(): Select
    {
        return Select::make('unit_id')->label(__('fields.unit'))
            ->options(fn () => Unit::query()->where('is_adjustable', true)->whereNull('organization_id')->get()
                ->mapWithKeys(fn (Unit $u) => [$u->id => $u->name]))
            ->required()->live();
    }

    /** @param Closure(Get): ?string $organizationId */
    public static function farmSelect(Closure $organizationId): Select
    {
        return Select::make('farm_id')->label(__('fields.farm'))
            ->options(function (Get $get) use ($organizationId) {
                $user = auth()->user();
                $farms = Farm::query()->withoutGlobalScopes()->where('organization_id', $organizationId($get))->orderBy('name')->get();
                if ($user instanceof User && ! $user->is_platform_admin) {
                    $access = app(AccessManager::class);
                    $farms = $farms->filter(fn (Farm $f) => $access->canAccessFarm($user, $f));
                }

                return $farms->pluck('name', 'id');
            })
            ->placeholder(__('fields.whole_organization'))
            ->helperText(__('fields.unit_override_farm_help'))
            ->rules([
                fn (Get $get, ?UnitOverride $record): UnitOverrideScope => new UnitOverrideScope($organizationId($get), $get('unit_id'), $record?->getKey()),
            ]);
    }

    public static function valueInput(): TextInput
    {
        return TextInput::make('to_base_factor')->label(__('fields.unit_size'))
            ->numeric()->required()->gt(0)
            ->helperText(function (Get $get): string {
                $unit = Unit::query()->find($get('unit_id'));

                return $unit
                    ? __('fields.unit_size_help', ['base' => $unit->dimension->baseUnitCode(), 'default' => rtrim(rtrim($unit->to_base_factor, '0'), '.')])
                    : __('fields.unit_size_pick_unit');
            });
    }

    public static function notes(): Textarea
    {
        return Textarea::make('notes')->label(__('fields.notes'))->columnSpanFull();
    }

    public static function table(Table $table, bool $withOrganization = false): Table
    {
        $columns = [
            TextColumn::make('unit.name')->label(__('fields.unit')),
            TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
            TextColumn::make('to_base_factor')->label(__('fields.unit_size'))
                ->formatStateUsing(fn (string $state) => rtrim(rtrim($state, '0'), '.')),
            TextColumn::make('updated_at')->label(__('fields.updated_at'))->dateTime()->sortable(),
        ];
        if ($withOrganization) {
            array_unshift($columns, TextColumn::make('organization.name')->label(__('resources.organization.singular'))->searchable());
        }

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['unit', 'farm' => fn ($q) => $q->withoutGlobalScopes(), 'organization']))
            ->columns($columns)
            ->filters([
                SelectFilter::make('unit_id')->label(__('fields.unit'))
                    ->options(fn () => Unit::query()->where('is_adjustable', true)->get()->mapWithKeys(fn (Unit $u) => [$u->id => $u->name])),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
