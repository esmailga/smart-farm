<?php

namespace App\Filament\Org\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Enums\PermissionEffect;
use App\Domains\Access\Enums\PermissionScope;
use App\Domains\Access\Enums\Role;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Domains\Tenancy\Services\Members;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\MembershipResource\Pages;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Members of the organization. Owners add staff here; doctors and engineers from outside
 * are provided by the platform, which fixes their role and caps their permissions.
 */
class MembershipResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Membership::class;

    protected static string $translationKey = 'membership';

    protected static ?string $navigationGroupKey = 'organization';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $tenantOwnershipRelationshipName = 'organization';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('person')->label(__('fields.name'))->columnSpanFull()
                ->state(fn (?Membership $record) => $record?->user ? $record->user->name.' · '.$record->user->email : null),
            Text::make(__('fields.provided_by_platform_help'))->color('info')->columnSpanFull()
                ->visible(fn (?Membership $record) => $record?->isProvided() ?? false),
            ...static::accessFields(),
            TextEntry::make('membership_source')->label(__('fields.membership_type'))
                ->state(fn (?Membership $record) => static::sourceLabel($record)),
            Select::make('status')->label(__('fields.status'))
                ->options(MembershipStatus::class)->required(),
            DateTimePicker::make('expires_at')->label(__('fields.expires_at'))
                ->helperText(__('fields.expires_at_help')),
            ...static::permissionFields(),
        ]);
    }

    /** Form state key of a permission (dots would nest the state). */
    public static function permissionKey(Permission $permission): string
    {
        return str_replace('.', '__', $permission->value);
    }

    /**
     * The owner's per-member permission checkboxes, on top of the role. Not shown for the owner,
     * and hidden while the role is being changed (a new role starts from its own permissions).
     *
     * @return list<Component>
     */
    public static function permissionFields(): array
    {
        $members = app(Members::class);
        $currentRole = fn (?Membership $record) => $record ? $members->role($record) : null;
        $sections = [];
        foreach (Permission::groups() as $group => $permissions) {
            $rows = [];
            foreach ($permissions as $permission) {
                if ($permission->isOwnerOnly()) {
                    continue;
                }
                $key = static::permissionKey($permission);
                $rows[] = Checkbox::make("permissions.{$key}.allowed")->label($permission->getLabel())->live()
                    ->disabled(fn (?Membership $record) => $record !== null && (
                        ! $members->platformAllows($record, $permission)
                        || ($permission === Permission::OrganizationPanelOpen && $currentRole($record) === Role::Worker)
                    ))
                    ->helperText(function (Get $get, ?Membership $record) use ($members, $permission, $key, $currentRole): ?string {
                        if ($record === null) {
                            return null;
                        }
                        if ($permission === Permission::OrganizationPanelOpen && $currentRole($record) === Role::Worker) {
                            return __('fields.worker_panel_unavailable');
                        }
                        if (! $members->platformAllows($record, $permission)) {
                            return __('fields.permission_beyond_platform');
                        }
                        $fromRole = $members->roleHas($record, $permission);
                        $allowed = (bool) $get("permissions.{$key}.allowed");

                        return match (true) {
                            $allowed && ! $fromRole => __('fields.permission_added'),
                            ! $allowed && $fromRole => __('fields.permission_removed'),
                            $fromRole => __('fields.permission_in_role'),
                            default => __('fields.permission_not_in_role'),
                        };
                    });
                $rows[] = $permission->isFarmScoped()
                    ? Select::make("permissions.{$key}.scope")->label(__('fields.applies_on'))
                        ->options(PermissionScope::class)->selectablePlaceholder(false)
                        ->visible(fn (Get $get) => (bool) $get("permissions.{$key}.allowed") && ! Members::seesEveryFarm(Role::tryFrom((string) $get('role'))))
                    : Group::make();
            }
            $sections[] = Fieldset::make(__('fields.permission_groups.'.$group))->columns(2)->schema($rows);
        }

        return [
            Section::make(__('fields.permissions'))->description(__('fields.permissions_help'))->columnSpanFull()->collapsible()
                ->visible(fn (?Membership $record) => $record !== null && $currentRole($record) !== Role::OrgOwner)
                ->schema([
                    Text::make(__('fields.permissions_role_changed'))->color('warning')
                        ->visible(fn (Get $get, ?Membership $record) => (string) $get('role') !== (string) $currentRole($record)?->value),
                    Group::make($sections)
                        ->visible(fn (Get $get, ?Membership $record) => (string) $get('role') === (string) $currentRole($record)?->value),
                ]),
        ];
    }

    /**
     * Role and farms: owners and farm managers see every farm, everyone else only the
     * farms ticked here (a consultant doctor typically one or two).
     *
     * @return list<Component|Field>
     */
    public static function accessFields(): array
    {
        return [
            Select::make('role')->label(__('fields.role'))->required()->live()
                ->options(fn (?Membership $record) => $record && app(Members::class)->role($record) === Role::OrgOwner
                    ? [Role::OrgOwner->value => Role::OrgOwner->getLabel()]
                    : collect(Members::assignableRoles())->mapWithKeys(fn (Role $r) => [$r->value => $r->getLabel()])->all())
                ->disabled(fn (?Membership $record) => $record && ($record->isProvided() || app(Members::class)->role($record) === Role::OrgOwner))
                ->helperText(fn (?Membership $record) => $record?->isProvided() ? __('fields.provided_role_help') : null),
            CheckboxList::make('farm_ids')->label(__('fields.farms'))->columns(2)
                ->options(fn () => Farm::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText(__('fields.member_farms_help'))
                ->hidden(fn (Get $get) => Members::seesEveryFarm(Role::tryFrom((string) $get('role')))),
        ];
    }

    public static function table(Table $table): Table
    {
        $members = app(Members::class);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label(__('fields.name'))->searchable(['name', 'email'])
                    ->description(fn (Membership $record) => $record->user?->email),
                TextColumn::make('role')->label(__('fields.role'))->badge()->color('gray')
                    ->state(fn (Membership $record) => $members->role($record)?->getLabel()),
                TextColumn::make('farms')->label(__('fields.farms'))->limitList(2)->listWithLineBreaks()
                    ->state(fn (Membership $record) => Members::seesEveryFarm($members->role($record))
                        ? [__('fields.all_farms')]
                        : (Farm::query()->whereIn('id', $members->farmIds($record))->orderBy('name')->pluck('name')->all() ?: ['—'])),
                TextColumn::make('permission_changes')->label(__('fields.permission_changes'))->badge()->color('warning')
                    ->state(function (Membership $record) use ($members): ?string {
                        $changes = collect($members->permissionChanges($record));
                        $added = $changes->where('effect', PermissionEffect::Added)->count();
                        $removed = $changes->where('effect', PermissionEffect::Removed)->count();

                        return $changes->isEmpty() ? null : trim(($added ? "+{$added} " : '').($removed ? "−{$removed}" : ''));
                    })->placeholder('—'),
                TextColumn::make('membership_type')->label(__('fields.membership_type'))->badge()
                    ->state(fn (Membership $record) => static::sourceLabel($record))
                    ->color(fn (Membership $record) => $record->isProvided() ? 'info' : 'gray'),
                TextColumn::make('status')->label(__('fields.status'))->badge(),
                TextColumn::make('expires_at')->label(__('fields.expires_at'))->dateTime()
                    ->placeholder(__('fields.never')),
            ])
            ->filters([
                SelectFilter::make('membership_type')->label(__('fields.membership_type'))->options(MembershipType::class),
                SelectFilter::make('status')->label(__('fields.status'))->options(MembershipStatus::class),
            ])
            ->recordActions([EditAction::make()]);
    }

    /** "Staff member", or "Provided by the platform" for vetted doctors and engineers. */
    public static function sourceLabel(?Membership $record): ?string
    {
        return match (true) {
            $record === null => null,
            $record->isProvided() => __('fields.provided_by_platform'),
            default => $record->membership_type->getLabel(),
        };
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMemberships::route('/'),
            'edit' => Pages\EditMembership::route('/{record}/edit'),
        ];
    }
}
