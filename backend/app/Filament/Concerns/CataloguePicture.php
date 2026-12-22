<?php

namespace App\Filament\Concerns;

use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** A picture field of a catalogue item (crop, symptom, disease), saved on the public disk. */
final class CataloguePicture
{
    public static function make(string $directory, ImageUse $use, int $maxKb): FileUpload
    {
        return $use->prepare(FileUpload::make('image_path'))
            ->disk('public')->directory($directory)->visibility('public')
            ->maxSize($maxKb)
            ->saveUploadedFileUsing(fn (BaseFileUpload $component, TemporaryUploadedFile $file): string => app(ImageUploads::class)
                ->storeOne($file, $directory, $use, auth()->user(), $component->getStatePath(), disk: 'public',
                    place: $directory.'/'.($component->getRecord()?->getKey() ?? Str::uuid7()))->path);
    }
}
