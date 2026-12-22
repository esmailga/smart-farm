<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestFile;
use App\Domains\Farms\Models\Farm;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The lab's report or a field photo of a soil, water or leaf test, for people who can see the test. */
class LabTestFileController extends Controller
{
    public function show(Farm $farm, LabTestFile $file): StreamedResponse
    {
        $test = LabTest::query()->findOrFail($file->lab_test_id);
        abort_unless($test->farm_id === $farm->id, 404);
        Gate::authorize('view', $test);

        return Storage::disk($file->disk)->response($file->path, $file->name, [
            'Content-Type' => $file->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
