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
        /** SHA-256 of the file as it was uploaded, to spot the same picture sent twice. */
        public string $originalHash,
        /** SHA-256 of the saved file. */
        public string $hash,
    ) {}

    public function delete(): void
    {
        Storage::disk($this->disk)->delete($this->path);
    }
}
