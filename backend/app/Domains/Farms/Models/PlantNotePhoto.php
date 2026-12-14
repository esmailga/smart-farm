<?php

namespace App\Domains\Farms\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A photo on a plant note. Stored privately and served only to people who can see the plant.
 *
 * @property string $id
 * @property string $plant_note_id
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size
 */
class PlantNotePhoto extends Model
{
    use HasUuids;

    protected $fillable = ['plant_note_id', 'disk', 'path', 'mime', 'size'];

    protected static function booted(): void
    {
        static::deleted(fn (PlantNotePhoto $photo) => Storage::disk($photo->disk)->delete($photo->path));
    }

    /** @return BelongsTo<PlantNote, $this> */
    public function note(): BelongsTo
    {
        return $this->belongsTo(PlantNote::class, 'plant_note_id');
    }
}
