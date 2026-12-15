<?php

namespace App\Domains\Health\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * A photo taken when the case was reported or at an examination. Served only through
 * the case page (private storage).
 *
 * @property string $id
 * @property string $health_case_id
 * @property string|null $health_case_examination_id
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property string|null $uploaded_by
 */
class HealthCasePhoto extends Model
{
    use HasUuids;

    protected $fillable = ['health_case_id', 'health_case_examination_id', 'disk', 'path', 'mime', 'size', 'uploaded_by'];

    protected static function booted(): void
    {
        static::deleted(fn (HealthCasePhoto $photo) => Storage::disk($photo->disk)->delete($photo->path));
    }
}
