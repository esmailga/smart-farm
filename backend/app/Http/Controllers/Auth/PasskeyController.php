<?php

namespace App\Http\Controllers\Auth;

use App\Domains\Access\Services\PasskeyOffer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Passkeys\Passkey;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Asking to save Face ID or a fingerprint, and the page listing the saved phones. */
class PasskeyController extends Controller
{
    public function __construct(private readonly PasskeyOffer $offer) {}

    /** Shown once per phone, right after signing in with a password. */
    public function offer(): Response
    {
        return Inertia::render('Auth/OfferPasskey');
    }

    /** The person's answer; then on to the page they were going to, which can be in a panel. */
    public function answer(Request $request): HttpResponse
    {
        $data = $request->validate(['saved' => ['required', 'boolean']]);
        /** @var User $user */
        $user = $request->user();
        $data['saved'] ? $this->offer->rememberSaved($user) : $this->offer->askLater($user);

        return Inertia::location($this->offer->next());
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Account/Passkeys', [
            'passkeys' => $user->passkeys()->latest('id')->get()->map(fn (Passkey $passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'keeper' => $passkey->authenticator,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ]),
        ]);
    }
}
