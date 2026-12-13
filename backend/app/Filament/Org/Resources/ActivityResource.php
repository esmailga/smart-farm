<?php

namespace App\Filament\Org\Resources;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Concerns\ActivityLogTable;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\ActivityResource\Pages;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

/** Activity of the current organization. Read-only; organization owners only. */
class ActivityResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Activity::class;

    protected static string $translationKey = 'activity';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function table(Table $table): Table
    {
        return ActivityLogTable::table($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ActivityLogTable::infolist($schema);
    }

    protected static ?string $navigationGroupKey = 'organization';

    protected static bool $isScopedToTenant = false;

    /** Scoped manually: the activity table has organization_id but no Eloquent relationship. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('organization_id', Filament::getTenant()?->getKey());
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();
        $organization = Filament::getTenant();

        return $user instanceof User
            && $organization instanceof Organization
            && app(AccessManager::class)
                ->can($user, $organization, Permission::ActivityView);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListActivities::route('/'),
            'view' => Pages\ViewActivity::route('/{record}'),
        ];
    }
}
