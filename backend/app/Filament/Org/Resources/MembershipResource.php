<?php

namespace App\Filament\Org\Resources;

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
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Members and consultants of the organization. Inviting new people arrives with
 * the invitation flow; here owners manage type, status and expiry.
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
            ...static::accessFields(),
            Select::make('membership_type')->label(__('fields.membership_type'))
                ->options(MembershipType::class)->required(),
            Select::make('status')->label(__('fields.status'))
                ->options(MembershipStatus::class)->required(),
            DateTimePicker::make('expires_at')->label(__('fields.expires_at'))
                ->helperText(__('fields.expires_at_help')),
        ]);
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
                ->disabled(fn (?Membership $record) => $record && app(Members::class)->role($record) === Role::OrgOwner),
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
                TextColumn::make('user.name')->label(__('fields.name'))->searchable(),
                TextColumn::make('user.email')->label(__('fields.email'))->searchable(),
                TextColumn::make('role')->label(__('fields.role'))->badge()->color('gray')
                    ->state(fn (Membership $record) => $members->role($record)?->getLabel()),
                TextColumn::make('farms')->label(__('fields.farms'))->limitList(2)->listWithLineBreaks()
                    ->state(fn (Membership $record) => Members::seesEveryFarm($members->role($record))
                        ? [__('fields.all_farms')]
                        : (Farm::query()->whereIn('id', $members->farmIds($record))->orderBy('name')->pluck('name')->all() ?: ['—'])),
                TextColumn::make('membership_type')->label(__('fields.membership_type'))->badge(),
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
