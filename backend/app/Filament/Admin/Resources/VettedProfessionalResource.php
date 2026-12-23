<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Professionals\Enums\ProfessionalStatus;
use App\Domains\Professionals\Enums\ProfessionalType;
use App\Domains\Professionals\Models\VettedProfessional;
use App\Domains\Professionals\Services\Professionals;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\VettedProfessionalResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HealthCaseResource\Pages\ViewHealthCase;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Doctors and engineers the platform has vetted, each with a permission limit: the most they
 * may do in any organization they are provided to. Owners can only take permissions away.
 */
class VettedProfessionalResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = VettedProfessional::class;

    protected static string $translationKey = 'vetted_professional';

    protected static ?string $navigationGroupKey = 'professionals';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('user_id')->label(__('fields.person'))->required()->searchable()
                ->relationship('user', 'name')
                ->getOptionLabelFromRecordUsing(fn (User $record) => $record->name.' · '.$record->email)
                ->createOptionForm([
                    TextInput::make('name')->label(__('fields.name'))->required()->maxLength(255),
                    TextInput::make('email')->label(__('fields.email'))->email()->required()->unique('users', 'email'),
                    TextInput::make('password')->label(__('fields.password'))->password()->revealable()->required()->rule('min:8'),
                ])
                ->disabledOn('edit'),
            Select::make('type')->label(__('fields.professional_type'))->options(ProfessionalType::class)->required()->live()
                ->disabledOn('edit')
                ->afterStateUpdated(function (Set $set, $state): void {
                    $type = $state instanceof ProfessionalType ? $state : ProfessionalType::tryFrom((string) $state);
                    foreach (static::limitState($type ? VettedProfessional::defaultPermissions($type) : []) as $group => $values) {
                        $set("limit.{$group}", $values);
                    }
                }),
            TextInput::make('region')->label(__('fields.region'))->maxLength(255),
            TagsInput::make('languages')->label(__('fields.languages')),
            Textarea::make('specialties')->label(__('fields.specialties'))->rows(3)->columnSpanFull(),
            Textarea::make('notes')->label(__('fields.vetting_notes'))->helperText(__('fields.vetting_notes_help'))->rows(3)->columnSpanFull(),
            Section::make(__('fields.platform_limit'))->description(__('fields.platform_limit_help'))->columnSpanFull()->collapsible()
                ->schema(collect(Permission::groups())->map(fn (array $permissions, string $group) => CheckboxList::make("limit.{$group}")
                    ->label(__('fields.permission_groups.'.$group))->columns(2)->bulkToggleable()
                    ->options(collect($permissions)->reject(fn (Permission $p) => $p->isOwnerOnly())
                        ->mapWithKeys(fn (Permission $p) => [$p->value => $p->getLabel()])->all()))->values()->all()),
        ]);
    }

    /**
     * Permissions split by the groups of the form.
     *
     * @param  list<string>  $permissions
     * @return array<string, list<string>>
     */
    public static function limitState(array $permissions): array
    {
        $state = [];
        foreach (Permission::groups() as $group => $groupPermissions) {
            $state[$group] = array_values(array_intersect(array_map(fn (Permission $p) => $p->value, $groupPermissions), $permissions));
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $limit
     * @return list<string>
     */
    public static function limitFromState(array $limit): array
    {
        return Professionals::cleanPermissions(collect($limit)->flatten()->map(fn ($v) => (string) $v)->all());
    }

    public static function table(Table $table): Table
    {
        $professionals = app(Professionals::class);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->recordClasses('sf-stack-actions')
            ->columns([
                TextColumn::make('user.name')->label(__('fields.name'))->searchable(['name', 'email'])
                    ->description(fn (VettedProfessional $record) => $record->user?->email),
                TextColumn::make('type')->label(__('fields.professional_type'))->badge(),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('region')->label(__('fields.region'))->placeholder('—')->toggleable(),
                TextColumn::make('organizations')->label(__('resources.organization.plural'))->listWithLineBreaks()->limitList(2)
                    ->state(fn (VettedProfessional $record) => $professionals->organizationsServed($record)->pluck('name')->all() ?: ['—']),
                TextColumn::make('workload')->label(__('fields.workload'))
                    ->state(fn (VettedProfessional $record) => $professionals->workload($record)),
                TextColumn::make('vetted_at')->label(__('fields.vetted_at'))->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')->label(__('fields.professional_type'))->options(ProfessionalType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(ProfessionalStatus::class),
            ])
            ->recordActions([
                EditAction::make(),
                static::provideAction(),
                Action::make('withdraw')->label(__('actions.withdraw_professional'))->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->visible(fn (VettedProfessional $record) => $record->isActive())
                    ->modalDescription(__('messages.withdraw_professional_help'))
                    ->schema([Textarea::make('reason')->label(__('fields.reason'))->required()->rows(3)])
                    ->action(function (VettedProfessional $record, array $data): void {
                        app(Professionals::class)->withdraw($record, $data['reason'], auth()->user());
                        Notification::make()->success()->title(__('messages.professional_withdrawn'))->send();
                    }),
                Action::make('reinstate')->label(__('actions.reinstate_professional'))->icon(Heroicon::OutlinedArrowUturnLeft)->color('success')
                    ->visible(fn (VettedProfessional $record) => ! $record->isActive())->requiresConfirmation()
                    ->action(function (VettedProfessional $record): void {
                        app(Professionals::class)->reinstate($record);
                        Notification::make()->success()->title(__('messages.professional_reinstated'))->send();
                    }),
            ]);
    }

    /** Provide them to an organization directly, for example a consultant the owner had added before. */
    public static function provideAction(): Action
    {
        $professionals = app(Professionals::class);
        $farms = function (Get $get, VettedProfessional $record) use ($professionals): array {
            $organization = Organization::query()->find($get('organization_id'));

            return $organization ? $professionals->requestableFarms($organization, $record->type)->pluck('name', 'id')->all() : [];
        };

        return Action::make('provide')->label(__('actions.provide_to_organization'))->icon(Heroicon::OutlinedBuildingOffice2)
            ->visible(fn (VettedProfessional $record) => $record->isActive())
            ->schema([
                Select::make('organization_id')->label(__('resources.organization.singular'))->required()->searchable()->live()
                    ->options(fn () => Organization::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all()),
                CheckboxList::make('farm_ids')->label(__('fields.farms'))->required()->columns(2)
                    ->options($farms)
                    ->helperText(fn (VettedProfessional $record) => __('fields.request_farms_help', ['type' => $record->type->getLabel()])),
            ])
            ->action(function (VettedProfessional $record, array $data) use ($professionals): void {
                $organization = Organization::query()->findOrFail($data['organization_id']);
                ViewHealthCase::guard(fn () => $professionals->provideDirectly($record, $organization, array_values($data['farm_ids'] ?? []), auth()->user()));
                Notification::make()->success()->title(__('messages.professional_provided', ['organization' => $organization->name]))->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVettedProfessionals::route('/'),
            'create' => Pages\CreateVettedProfessional::route('/create'),
            'edit' => Pages\EditVettedProfessional::route('/{record}/edit'),
        ];
    }
}
