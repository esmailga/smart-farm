<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\ImageUploadResource\Pages;
use App\Filament\Concerns\TranslatedResource;
use App\Support\Uploads\ImageUpload;
use App\Support\Uploads\ImageUse;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Pictures used in more than one place, next to the earlier one. Read-only. */
class ImageUploadResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = ImageUpload::class;

    protected static string $translationKey = 'image_upload';

    protected static ?string $navigationGroupKey = 'system';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNotNull('repeats_id')
            ->with(['user', 'organization', 'farm', 'repeats.user', 'repeats.organization', 'repeats.farm']);
    }

    public static function table(Table $table): Table
    {
        $url = fn (?ImageUpload $upload) => $upload ? route('image-uploads.show', $upload) : null;

        return $table
            ->columns([
                ImageColumn::make('picture')->label(__('uploads.picture'))->imageHeight(72)->state(fn (ImageUpload $record) => $url($record))
                    ->url(fn (ImageUpload $record) => $url($record), true),
                TextColumn::make('use')->label(__('uploads.used_in'))->state(fn (ImageUpload $record) => $record->summary())->wrap()
                    ->description(fn (ImageUpload $record) => self::byAndWhen($record)),
                ImageColumn::make('earlier_picture')->label(__('uploads.earlier_picture'))->imageHeight(72)->state(fn (ImageUpload $record) => $url($record->repeats))
                    ->url(fn (ImageUpload $record) => $url($record->repeats), true),
                TextColumn::make('earlier')->label(__('uploads.first_used_in'))->state(fn (ImageUpload $record) => $record->repeats?->summary())->wrap()
                    ->description(fn (ImageUpload $record) => $record->repeats ? self::byAndWhen($record->repeats) : null),
            ])
            ->filters([
                SelectFilter::make('use')->label(__('uploads.used_in'))->options(ImageUse::class),
                SelectFilter::make('organization_id')->label(__('resources.organization.singular'))
                    ->options(fn () => Organization::query()->pluck('name', 'id'))->searchable(),
            ])
            ->emptyStateHeading(__('uploads.none'))
            ->defaultSort('created_at', 'desc');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListImageUploads::route('/')];
    }

    private static function byAndWhen(ImageUpload $upload): string
    {
        // Isolated, so an Arabic name does not reorder an English date.
        return "\u{2068}".($upload->user?->name ?? '—')."\u{2069} · ".$upload->created_at->translatedFormat('j M Y H:i');
    }
}
