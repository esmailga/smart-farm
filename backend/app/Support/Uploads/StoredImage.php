<?php

namespace App\Support\Uploads;

use Illuminate\Support\Facades\Storage;

/** An uploaded image after it was cleaned and saved. */
final readonly class StoredImage
{
    public function __construct(
        public string $disk,
        public string $path,
        public string $mime,
        public int $size,
        /** The picture is already used in another place. */
        public bool $reused = false,
    ) {}

    public function delete(): void
    {
        Storage::disk($this->disk)->delete($this->path);
        ImageUpload::query()->where('disk', $this->disk)->where('path', $this->path)->delete();
    }
}
