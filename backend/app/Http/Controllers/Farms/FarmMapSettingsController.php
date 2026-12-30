<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Services\AddressGeocoder;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Address geocoding for farm settings and locking/unlocking a farm's map viewport. */
class FarmMapSettingsController extends Controller
{
    public function geocode(Request $request, AddressGeocoder $geocoder, AccessManager $access): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $allowed = $user->is_platform_admin
            || $user->usableOrganizations()->get()->contains(
                fn (Organization $organization) => $access->can($user, $organization, Permission::FarmsManage),
            );
        abort_unless($allowed, 403);

        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:200'],
        ]);

        return response()->json([
            'results' => $geocoder->search($data['q'], app()->getLocale()),
        ]);
    }

    public function updateLock(Request $request, Farm $farm, GeoJson $geo, MapPresenter $presenter): JsonResponse
    {
        Gate::authorize('lockMap', $farm);

        $data = $request->validate([
            'map_locked' => ['required', 'boolean'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'map_zoom' => ['nullable', 'integer', 'between:6,20'],
        ]);

        $locking = (bool) $data['map_locked'];

        if ($locking) {
            $hasExistingBounds = $presenter->bounds($farm) !== null;

            if (! $hasExistingBounds && isset($data['latitude'], $data['longitude'])) {
                $farm->location = $geo->point((float) $data['longitude'], (float) $data['latitude']);
            }
            if (isset($data['map_zoom']) && ($farm->map_zoom === null || ! $hasExistingBounds)) {
                $farm->map_zoom = (int) $data['map_zoom'];
            }

            if ($farm->location === null && ! $hasExistingBounds) {
                throw ValidationException::withMessages([
                    'map_locked' => __('messages.map_lock_needs_location'),
                ]);
            }

            $farm->map_locked = true;
            $farm->save();
        } else {
            $farm->forceFill(['map_locked' => false])->save();
        }

        $farm->refresh();

        return response()->json([
            'map_locked' => (bool) $farm->map_locked,
            'map_zoom' => $farm->map_zoom,
            'location' => $presenter->farmLocation($farm),
            'lock_bounds' => $farm->map_locked ? $presenter->lockBounds($farm) : null,
            'lock_min_zoom' => $farm->map_locked ? $presenter->lockMinZoom($farm) : null,
        ]);
    }
}
