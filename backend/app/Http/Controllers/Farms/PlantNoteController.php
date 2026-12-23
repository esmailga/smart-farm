<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantNotePhoto;
use App\Domains\Farms\Services\PlantTimeline;
use App\Http\Controllers\Controller;
use App\Support\Uploads\ImageUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Notes on a plant's history. New notes are text only; photos added to older notes still show. */
class PlantNoteController extends Controller
{
    public function timeline(Farm $farm, Plant $plant, PlantTimeline $timeline): JsonResponse
    {
        Gate::authorize('view', $plant);

        return response()->json(['timeline' => $timeline->for($plant)]);
    }

    public function store(Request $request, Farm $farm, Plant $plant, PlantTimeline $timeline): JsonResponse
    {
        Gate::authorize('create', [PlantNote::class, $farm]);

        $data = $request->validate([
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        PlantNote::query()->create([
            'organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'plant_id' => $plant->id,
            'observed_on' => $data['observed_on'], 'body' => $data['body'], 'created_by' => $request->user()?->id,
        ]);

        return response()->json(['timeline' => $timeline->for($plant)], 201);
    }

    public function destroy(Farm $farm, Plant $plant, PlantNote $note, PlantTimeline $timeline): JsonResponse
    {
        abort_unless($plant->farm_id === $farm->id && $note->plant_id === $plant->id, 404);
        Gate::authorize('delete', $note);

        DB::transaction(function () use ($note): void {
            $note->photos->each->delete();
            $note->delete();
        });

        return response()->json(['timeline' => $timeline->for($plant)]);
    }

    public function photo(Farm $farm, PlantNotePhoto $photo, ImageUploads $images): StreamedResponse
    {
        $note = PlantNote::query()->withoutGlobalScopes()->findOrFail($photo->plant_note_id);
        abort_unless($note->farm_id === $farm->id && $note->deleted_at === null, 404);
        Gate::authorize('view', $note);

        return $images->response($photo->disk, $photo->path);
    }
}
