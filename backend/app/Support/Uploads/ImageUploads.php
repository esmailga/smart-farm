<?php

namespace App\Support\Uploads;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use finfo;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one way images get into storage. The uploaded bytes are never kept: the picture is
 * decoded and written again, which drops GPS and other hidden data and anything that is
 * not a picture. Also holds the hourly limit per person and the storage limit per farm.
 */
class ImageUploads
{
    /** SVG is left out on purpose: it can carry scripts. */
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public const PER_HOUR = 35;

    /** Decoding needs about 4 bytes per pixel, however small the file is. */
    private const MAX_MEGAPIXELS = 50;

    /** Look-alikes compared closely per image. */
    private const CLOSE_LOOKS = 20;

    private const DECODE_MEMORY = '512M';

    /** Types shown in the browser; anything else stored in the past is only downloaded. */
    private const SHOWN = [...self::TYPES, 'image/gif', 'image/bmp', 'image/heic', 'image/heif'];

    public function __construct(private readonly Entitlements $entitlements) {}

    /** @return list<string> validation rules for one image */
    public static function rules(int $maxKb): array
    {
        return ['file', 'mimetypes:'.implode(',', self::TYPES), 'max:'.$maxKb];
    }

    /** @param string $field the form field that gets the error */
    public function storeOne(UploadedFile $file, string $directory, ImageUse $use, ?User $by, string $field, ?Farm $farm = null, ?string $disk = null, ?string $place = null): StoredImage
    {
        return $this->store([$file], $directory, $use, $by, $field, $farm, $disk, $place)[0];
    }

    /**
     * Saves all the images or none. Pass the farm when they count towards its storage.
     *
     * @param  list<UploadedFile>  $files
     * @param  string|null  $place  the record the images belong to, when the folder is shared by several
     * @return list<StoredImage>
     */
    public function store(array $files, string $directory, ImageUse $use, ?User $by, string $field, ?Farm $farm = null, ?string $disk = null, ?string $place = null): array
    {
        if ($files === []) {
            return [];
        }
        $files = array_values($files);
        if ($by !== null) {
            $this->countTowards('hour:'.$by->getKey(), self::PER_HOUR, 3600, count($files), $field, 'messages.photo_hourly_limit');
        }

        $images = [];
        $hashes = [];
        try {
            foreach ($files as $file) {
                $original = (string) $file->get();
                $hashes[] = hash('sha256', $original);
                $images[] = $this->clean($original, $use, $field);
            }
        } catch (ValidationException $e) {
            Log::warning('Image upload refused', ['user' => $by?->getKey(), 'use' => $use->name, 'ip' => request()->ip()]);
            $this->forgetOriginals($files);
            throw $e;
        }
        if ($farm !== null) {
            $this->assertFits($farm, array_sum(array_map(strlen(...), $images)), $field);
        }

        $disk ??= (string) config('filesystems.default');
        $stored = [];
        foreach ($images as $i => $bytes) {
            $path = trim($directory, '/').'/'.Str::random(40).'.webp';
            if (! Storage::disk($disk)->put($path, $bytes)) {
                array_walk($stored, fn (StoredImage $image) => $image->delete());
                throw ValidationException::withMessages([$field => __('messages.photo_upload_failed')]);
            }
            $stored[] = new StoredImage($disk, $path, 'image/webp', strlen($bytes),
                $this->remember($disk, $path, $bytes, $hashes[$i], $place ?? $directory, $use, $by, $farm));
        }
        $this->forgetOriginals($files);

        return $stored;
    }

    /** Bytes of photos kept for the farm: health cases, sample fruits and older plant notes. */
    public function usedBytes(Farm $farm): int
    {
        return (int) DB::table('health_case_photos')->join('health_cases', 'health_cases.id', '=', 'health_case_photos.health_case_id')
            ->where('health_cases.farm_id', $farm->id)->sum('health_case_photos.size')
            + (int) DB::table('fruit_measurements')->join('fruits', 'fruits.id', '=', 'fruit_measurements.fruit_id')
                ->where('fruits.farm_id', $farm->id)->sum('fruit_measurements.photo_size')
            + (int) DB::table('plant_note_photos')->join('plant_notes', 'plant_notes.id', '=', 'plant_note_photos.plant_note_id')
                ->where('plant_notes.farm_id', $farm->id)->sum('plant_note_photos.size');
    }

    /** Sends a stored image so that the browser can only ever treat it as a picture. */
    public function response(string $disk, string $path, bool $cache = true): StreamedResponse
    {
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);
        $mime = (string) $storage->mimeType($path);
        $shown = in_array($mime, self::SHOWN, true);

        return $storage->response($path, null, [
            'Content-Type' => $shown ? $mime : 'application/octet-stream',
            'Cache-Control' => $cache ? 'private, max-age=86400' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $shown ? 'inline' : 'attachment');
    }

    /**
     * Notes the upload and looks for the same picture in another place, in any organization.
     * If there is one, the image is still accepted and the platform admins are told.
     */
    private function remember(string $disk, string $path, string $bytes, string $originalHash, string $place, ImageUse $use, ?User $by, ?Farm $farm): bool
    {
        $hash = hash('sha256', $bytes);
        $fingerprint = ImageFingerprint::of($bytes);
        $earlier = $this->findEarlier($place, [$originalHash, $hash], $fingerprint, $bytes);
        $upload = ImageUpload::query()->create([
            'organization_id' => $farm->organization_id ?? tenant()?->getTenantKey(), 'farm_id' => $farm?->id, 'user_id' => $by?->getKey(),
            'use' => $use, 'place' => $place, 'disk' => $disk, 'path' => $path,
            'original_hash' => $originalHash, 'hash' => $hash, 'fingerprint' => $fingerprint, 'repeats_id' => $earlier?->id,
        ]);
        // A repeated receipt is part of the payment notification.
        if ($earlier !== null && $use !== ImageUse::Receipt) {
            Notification::send(User::query()->where('is_platform_admin', true)->where('is_active', true)->get(), new ImageReused($upload->id));
        }

        return $earlier !== null;
    }

    /** @param list<string> $hashes */
    private function findEarlier(string $place, array $hashes, ?string $fingerprint, string $bytes): ?ImageUpload
    {
        $elsewhere = fn () => ImageUpload::query()->where('place', '!=', $place);
        $exact = $elsewhere()->where(fn ($q) => $q->whereIn('original_hash', $hashes)->orWhereIn('hash', $hashes))->oldest()->first();
        if ($exact !== null || $fingerprint === null) {
            return $exact;
        }

        // The same photo sent from another page or phone has other bytes: compare the pictures.
        return $elsewhere()->whereRaw('bit_count(fingerprint # ?::bit(256)) <= ?', [$fingerprint, ImageFingerprint::MAX_DISTANCE])
            ->orderByRaw('bit_count(fingerprint # ?::bit(256))', [$fingerprint])->oldest()->limit(self::CLOSE_LOOKS)->get()
            ->first(function (ImageUpload $upload) use ($bytes): bool {
                $saved = Storage::disk($upload->disk)->get($upload->path);

                return $saved !== null && ImageFingerprint::same($bytes, $saved);
            });
    }

    /** Counts uploads against a limit; over it, nothing is counted and the field gets the message. */
    private function countTowards(string $key, int $max, int $seconds, int $count, string $field, string $message): void
    {
        $key = 'image-uploads:'.$key;
        if (RateLimiter::increment($key, $seconds, $count) > $max) {
            RateLimiter::decrement($key, $seconds, $count);
            throw ValidationException::withMessages([$field => __($message, [
                'max' => $max, 'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ])]);
        }
    }

    /**
     * Panel uploads wait in a temporary folder; the file as it was sent does not stay there.
     *
     * @param  list<UploadedFile>  $files
     */
    private function forgetOriginals(array $files): void
    {
        foreach ($files as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }
    }

    private function assertFits(Farm $farm, int $bytes, string $field): void
    {
        $limit = $this->entitlements->definedLimit($farm, FeatureCode::MaxPhotoStorage);
        if ($limit !== null && $this->usedBytes($farm) + $bytes > $limit * 1024 * 1024) {
            throw ValidationException::withMessages([$field => __('messages.photo_storage_full', ['limit' => $limit])]);
        }
    }

    /** The picture written again as WebP, which is smaller than JPEG and PNG. */
    private function clean(string $bytes, ImageUse $use, string $field): string
    {
        // Two readers have to agree on what the file is; its name and claimed type are never used.
        $info = @getimagesizefromstring($bytes);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($info === false || $info['mime'] !== $mime || ! in_array($mime, self::TYPES, true)) {
            throw ValidationException::withMessages([$field => __('messages.photo_unreadable')]);
        }
        if (self::MAX_MEGAPIXELS * 1_000_000 < $info[0] * $info[1]) {
            throw ValidationException::withMessages([$field => __('messages.photo_too_large_dimensions', ['mp' => self::MAX_MEGAPIXELS])]);
        }

        $memory = (string) ini_get('memory_limit');
        if ($memory !== '-1' && ini_parse_quantity($memory) < ini_parse_quantity(self::DECODE_MEMORY)) {
            ini_set('memory_limit', self::DECODE_MEMORY);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages([$field => __('messages.photo_unreadable')]);
        }

        $image = $this->shrink($image, $use->maxSide());
        if ($mime === 'image/jpeg') {
            $image = $this->upright($image, $bytes);
        }

        return $this->encode($image, $use->quality());
    }

    private function shrink(GdImage $image, int $maxSide): GdImage
    {
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = $maxSide / max($width, $height);
        if ($scale >= 1) {
            return $image;
        }
        $small = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);

        return $small;
    }

    /** Phones store photos sideways with a note on how to turn them; that note is dropped, so turn them here. */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        $orientation = self::orientation($bytes);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => 270, default => 0,
        };

        return $angle === 0 ? $image : imagerotate($image, $angle, 0);
    }

    /** Reads only the orientation note of a JPEG, so PHP's EXIF parser never runs on a stranger's file. */
    private static function orientation(string $jpeg): int
    {
        $start = strpos(substr($jpeg, 0, 65536), "Exif\0\0");
        if ($start === false) {
            return 1;
        }
        $tiff = substr($jpeg, $start + 6, 65536);
        [$short, $long] = str_starts_with($tiff, 'MM') ? ['n', 'N'] : ['v', 'V'];
        $read = fn (string $format, int $at, int $bytes): int => strlen($tiff) >= $at + $bytes ? unpack($format, $tiff, $at)[1] : 0;
        $directory = $read($long, 4, 4);
        for ($i = 0, $entries = min(100, $read($short, $directory, 2)); $i < $entries; $i++) {
            $entry = $directory + 2 + 12 * $i;
            if ($read($short, $entry, 2) === 0x0112) {
                return $read($short, $entry + 8, 2);
            }
        }

        return 1;
    }

    private function encode(GdImage $image, int $quality): string
    {
        ob_start();
        try {
            imagewebp($image, null, $quality);
        } finally {
            $bytes = (string) ob_get_clean();
        }

        return $bytes;
    }
}
