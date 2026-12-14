<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantNotePhoto;
use App\Domains\Farms\Services\PlantTimeline;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Notes and photos on a plant's history. */
class PlantNoteController extends Controller
{
    public const MAX_PHOTOS = 6;

    public const MAX_PHOTO_KB = 10240;

    public function timeline(Farm $farm, Plant $plant, PlantTimeline $timeline): JsonResponse
    {
        Gate::authorize('view', $plant);

        return response()->json(['timeline' => $timeline->for($plant)]);
    }

    public function store(Request $request, Farm $farm, Plant $plant, PlantTimeline $timeline): JsonResponse
    {
        Gate::authorize('create', [PlantNote::class, $farm]);

        $data = $request->validate([
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'body' => ['nullable', 'string', 'max:5000'],
            'photos' => ['nullable', 'array', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:'.self::MAX_PHOTO_KB],
        ]);
        if (blank($data['body'] ?? null) && empty($data['photos'])) {
            throw ValidationException::withMessages(['body' => __('messages.note_empty')]);
        }

        $disk = (string) config('filesystems.default');
        $stored = [];
        try {
            DB::transaction(function () use ($farm, $plant, $data, $request, $disk, &$stored): void {
                $note = PlantNote::query()->create([
                    'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'plant_id' => $plant->id,
                    'observed_on' => $data['observed_on'], 'body' => $data['body'] ?? null, 'created_by' => $request->user()?->id,
                ]);
                /** @var UploadedFile $file */
                foreach ($request->file('photos', []) as $file) {
                    $path = $file->store("plant-photos/{$farm->organization_id}/{$plant->id}", $disk);
                    if ($path === false) {
                        throw ValidationException::withMessages(['photos' => __('messages.photo_upload_failed')]);
                    }
                    $stored[] = $path;
                    $note->photos()->create(['disk' => $disk, 'path' => $path, 'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize()]);
                }
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($stored);
            throw $e;
        }

        return response()->json(['timeline' => $timeline->for($plant)], 201);
    }

    public function destroy(Farm $farm, Plant $plant, PlantNote $note, PlantTimeline $timeline): JsonResponse
    {
        abort_unless($note->plant_id === $plant->id, 404);
        Gate::authorize('delete', $note);

        DB::transaction(function () use ($note): void {
            $note->photos->each->delete();
            $note->delete();
        });

        return response()->json(['timeline' => $timeline->for($plant)]);
    }

    public function photo(Farm $farm, PlantNotePhoto $photo): StreamedResponse
    {
        $note = PlantNote::query()->withoutGlobalScopes()->findOrFail($photo->plant_note_id);
        abort_unless($note->farm_id === $farm->id && $note->deleted_at === null, 404);
        Gate::authorize('view', $note);

        return Storage::disk($photo->disk)->response($photo->path, null, [
            'Content-Type' => $photo->mime,
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
