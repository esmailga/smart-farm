<?php

namespace App\Filament\Org\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\Role;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\CropCalendarResource\Pages;
use App\Models\User;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Crop calendars: the platform defaults, the organization's own, and farms' own (set by
 * their managers). The most specific one is used to compare recorded stages.
 */
class CropCalendarResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = CropCalendar::class;

    protected static string $translationKey = 'crop_calendar';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 4;

    /** Platform calendars have no organization; visibility is handled by the model's scope. */
    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        return PanelFarms::limit(parent::getEloquentQuery());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('farm_id')->label(__('fields.farm'))
                ->options(fn () => static::farmOptions())
                ->placeholder(__('fields.whole_organization'))
                ->required(fn () => ! static::canManageOrganizationCalendars())
                ->helperText(__('fields.calendar_farm_help'))
                ->disabledOn('edit'),
            ...CalendarSchema::fields(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['variety', 'farm']))
            ->columns(CalendarSchema::columns())
            ->filters([
                SelectFilter::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops()),
                SelectFilter::make('farm_id')->label(__('fields.farm'))->options(fn () => static::farmOptions()),
            ])
            ->recordActions([
                static::copyAction(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->defaultSort('crop_id');
    }

    /** Copies a calendar (usually the platform's) to the organization or one farm, to adjust it there. */
    public static function copyAction(): Action
    {
        return Action::make('copy')
            ->label(__('actions.calendar_copy'))
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->visible(fn () => auth()->user()?->can('create', CropCalendar::class) ?? false)
            ->schema([
                Select::make('farm_id')->label(__('fields.farm'))->options(fn () => static::farmOptions())
                    ->placeholder(__('fields.whole_organization'))
                    ->required(fn () => ! static::canManageOrganizationCalendars())
                    ->helperText(__('fields.calendar_farm_help')),
            ])
            ->action(function (CropCalendar $record, array $data, $livewire) {
                $copy = static::copy($record, $data['farm_id'] ?? null);
                $livewire->redirect(static::getUrl('edit', ['record' => $copy]));
            });
    }

    public static function copy(CropCalendar $source, ?string $farmId): CropCalendar
    {
        if ($farmId !== null && ! array_key_exists($farmId, static::farmOptions())) {
            throw ValidationException::withMessages(['farm_id' => __('messages.calendar_farm_not_allowed')]);
        }
        if ($farmId === null && ! static::canManageOrganizationCalendars()) {
            throw ValidationException::withMessages(['farm_id' => __('messages.calendar_farm_not_allowed')]);
        }
        $exists = CropCalendar::query()->where('organization_id', tenant()->getTenantKey())->where('crop_id', $source->crop_id)
            ->where('crop_variety_id', $source->crop_variety_id)->where('farm_id', $farmId)->first();
        if ($exists) {
            return $exists;
        }

        return DB::transaction(function () use ($source, $farmId) {
            $copy = CropCalendar::query()->create([
                'organization_id' => tenant()->getTenantKey(), 'farm_id' => $farmId, 'crop_id' => $source->crop_id,
                'crop_variety_id' => $source->crop_variety_id, 'mode' => $source->mode, 'reference' => $source->reference, 'notes' => $source->notes,
            ]);
            foreach ($source->stages as $stage) {
                $copy->stages()->create($stage->only(['growth_stage_id', 'starts_at', 'ends_at', 'sort']));
            }

            return $copy;
        });
    }

    /** Farms whose calendar the current member may set. @return array<string, string> */
    public static function farmOptions(): array
    {
        $user = auth()->user();
        $organization = tenant();
        if (! $user instanceof User || ! $organization instanceof Organization) {
            return [];
        }
        $access = app(AccessManager::class);
        if (! $access->can($user, $organization, Permission::FarmsManage)) {
            return [];
        }

        return Farm::query()->orderBy('name')->get()
            ->filter(fn (Farm $farm) => $access->canOnFarm($user, $farm, Permission::FarmsManage) && PanelFarms::includes($farm))
            ->mapWithKeys(fn (Farm $farm) => [$farm->id => $farm->name])->all();
    }

    /** The organization's own calendars and the alert setting belong to its owners (like unit overrides). */
    public static function canManageOrganizationCalendars(): bool
    {
        $user = auth()->user();
        $organization = tenant();

        if (! $user instanceof User || ! $organization instanceof Organization) {
            return false;
        }

        return $user->is_platform_admin || app(AccessManager::class)->inOrganization($organization, fn () => $user->hasRole(Role::OrgOwner->value), $user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCropCalendars::route('/'),
            'create' => Pages\CreateCropCalendar::route('/create'),
            'edit' => Pages\EditCropCalendar::route('/{record}/edit'),
        ];
    }
}
