<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\TagCodeGenerator;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Target of the QR code printed on a plant tag. Tag codes are unique per
 * organization, so the plant is looked up among the organizations the user can open.
 */
class TagController extends Controller
{
    public function show(Request $request, string $code): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $code = TagCodeGenerator::normalize($code);

        $plant = Plant::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tag_code', $code)
            ->get()
            ->first(fn (Plant $plant) => Gate::forUser($user)->allows('view', $plant));

        abort_if($plant === null, 404);

        /** @var Farm $farm */
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plant->farm_id);

        return redirect()->route('farms.plants.show', ['farm' => $farm, 'plant' => $plant->id]);
    }
}
