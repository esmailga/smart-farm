<?php

namespace App\Support\Uploads;

use Filament\Forms\Components\FileUpload;
use Filament\Support\Contracts\HasLabel;

/** What an image is for. Each use is kept as small as it can be and still do its job. */
enum ImageUse: string implements HasLabel
{
    /** A doctor zooms in on spots and insects, so these stay the largest. */
    case CasePhoto = 'case_photo';
    case FruitPhoto = 'fruit_photo';
    /** The amount and reference number must stay readable. */
    case Receipt = 'receipt';
    case CropPicture = 'crop_picture';
    case HealthPicture = 'health_picture';

    public function getLabel(): string
    {
        return __('uploads.uses.'.$this->value);
    }

    /** Longest side in pixels. */
    public function maxSide(): int
    {
        return match ($this) {
            self::CasePhoto => 1600,
            self::Receipt => 1400,
            self::FruitPhoto => 1200,
            self::HealthPicture => 1000,
            self::CropPicture => 600,
        };
    }

    /** WebP quality, 0 to 100. */
    public function quality(): int
    {
        return match ($this) {
            self::CasePhoto, self::Receipt => 75,
            default => 70,
        };
    }

    /** Lets a panel form shrink the picture in the browser, so little is sent over the network. */
    public function prepare(FileUpload $field): FileUpload
    {
        return $field->acceptedFileTypes(ImageUploads::TYPES)
            ->automaticallyResizeImagesMode('contain')->automaticallyUpscaleImagesWhenResizing(false)
            ->automaticallyResizeImagesToWidth((string) $this->maxSide())->automaticallyResizeImagesToHeight((string) $this->maxSide());
    }
}
