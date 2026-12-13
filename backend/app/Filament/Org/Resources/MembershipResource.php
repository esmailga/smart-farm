<?php

namespace App\Filament\Org\Resources;

use App\Domains\Tenancy\Enums\MembershipStatus;
use App\Domains\Tenancy\Enums\MembershipType;
use App\Domains\Tenancy\Models\Membership;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\MembershipResource\Pages;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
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
            Select::make('membership_type')->label(__('fields.membership_type'))
                ->options(MembershipType::class)->required(),
            Select::make('status')->label(__('fields.status'))
                ->options(MembershipStatus::class)->required(),
            DateTimePicker::make('expires_at')->label(__('fields.expires_at'))
                ->helperText(__('fields.expires_at_help')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')->label(__('fields.name'))->searchable(),
                TextColumn::make('user.email')->label(__('fields.email'))->searchable(),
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
